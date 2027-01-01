<?php

namespace App\Console\Commands;

use App\Models\Unduh;
use App\Support\R2;
use finfo;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Copies Unduh covers and documents from before R2 into the bucket, byte for byte.
 *
 * An item only gets its new address after the file opened through the public domain is identical to the original.
 * The originals are never deleted, and every change is written to an SQL file that undoes it.
 */
class MoveUnduhToR2 extends Command
{
    protected $signature = 'unduh:move-to-r2
        {--execute : Salin file dan ganti alamatnya. Tanpa ini hanya memeriksa}
        {--limit=0 : Hanya kerjakan sekian file pertama, untuk percobaan}';

    protected $description = 'Salin sampul dan dokumen Unduh yang lama ke Cloudflare R2';

    public function handle(): int
    {
        $execute = (bool) $this->option('execute');
        $publicUrl = (string) config('filesystems.disks.'.R2::DISK.'.url');

        if ($execute && ! R2::isConfigured()) {
            $this->error('Cloudflare R2 belum diatur. Isi AWS_* di .env, lalu jalankan php artisan config:cache.');

            return self::FAILURE;
        }

        if ($execute && str_contains($publicUrl, '.r2.dev')) {
            $this->error('AWS_URL masih alamat r2.dev, yang diblokir Telkomsel. Ganti ke domain gambar dulu.');

            return self::FAILURE;
        }

        $files = $this->oldFiles();
        $limit = (int) $this->option('limit');
        $files = $limit > 0 ? array_slice($files, 0, $limit, true) : $files;

        $this->info(count($files).' file lama. '.($execute ? "Tujuan: {$publicUrl}" : 'Mode periksa, tidak ada yang diubah.'));

        $undo = storage_path('app/private/unduh-kembalikan-'.now()->format('Ymd-His').'.sql');
        $done = 0;
        $failed = [];

        foreach ($files as $url => $uses) {
            try {
                $contents = $this->download($url);

                if ($execute) {
                    $this->move($url, $contents, $uses, $undo);
                }

                $done++;
            } catch (Throwable $e) {
                $failed[] = [$this->describe($uses), $url, $e->getMessage()];
            }
        }

        $this->info($done.($execute ? ' file dipindahkan.' : ' file bisa dibaca dan siap dipindahkan.'));

        if ($execute && $done > 0) {
            $this->line("Catatan alamat lama: {$undo}");
        }

        if ($failed !== []) {
            $this->error(count($failed).' file gagal. Alamat lamanya tidak diubah:');
            $this->table(['Item', 'Alamat', 'Sebab'], $failed);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, list<array{id: int, column: string}>> where each old file is used, by URL
     */
    private function oldFiles(): array
    {
        $files = [];

        foreach (Unduh::orderBy('id')->get() as $item) {
            foreach (['cover', 'url'] as $column) {
                if (str_contains((string) $item->$column, '/assets/upload/unduh/')) {
                    $files[$item->$column][] = ['id' => $item->id, 'column' => $column];
                }
            }
        }

        return $files;
    }

    private function download(string $url): string
    {
        $response = Http::timeout(120)->retry(3, 1000, throw: false)->get($url);

        if (! $response->ok()) {
            throw new RuntimeException("HTTP {$response->status()}");
        }

        $contents = $response->body();

        if ($contents === '' || $this->mime($contents) === 'text/html') {
            throw new RuntimeException('Isinya bukan gambar atau dokumen');
        }

        return $contents;
    }

    /**
     * @param  list<array{id: int, column: string}>  $uses
     */
    private function move(string $url, string $contents, array $uses, string $undo): void
    {
        $extension = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        $path = 'unduh/'.Str::uuid().'.'.$extension;
        $newUrl = Storage::disk(R2::DISK)->url($path);

        try {
            R2::put($path, $contents, $this->mime($contents));

            if (! hash_equals(hash('sha256', $contents), hash('sha256', $this->download($newUrl)))) {
                throw new RuntimeException('Salinan di Cloudflare tidak sama dengan aslinya');
            }

            $sql = '';
            foreach ($uses as ['id' => $id, 'column' => $column]) {
                $sql .= sprintf("UPDATE unduh SET %1\$s = %2\$s WHERE id = %3\$d AND %1\$s = %4\$s;\n", $column, DB::getPdo()->quote($url), $id, DB::getPdo()->quote($newUrl));
            }

            // Written first, so no address changes without a record of the old one.
            if (file_put_contents($undo, $sql, FILE_APPEND | LOCK_EX) === false) {
                throw new RuntimeException('Catatan alamat lama tidak bisa ditulis');
            }

            DB::transaction(function () use ($uses, $url, $newUrl): void {
                foreach ($uses as ['id' => $id, 'column' => $column]) {
                    // Matching the old address too leaves alone an item that was edited in the meantime.
                    if (Unduh::whereKey($id)->where($column, $url)->update([$column => $newUrl]) !== 1) {
                        throw new RuntimeException('Item berubah saat dipindahkan. Jalankan lagi');
                    }
                }
            });
        } catch (Throwable $e) {
            R2::delete([$path]);

            throw $e;
        }
    }

    private function mime(string $contents): string
    {
        return (new finfo(FILEINFO_MIME_TYPE))->buffer($contents) ?: 'application/octet-stream';
    }

    /**
     * @param  list<array{id: int, column: string}>  $uses
     */
    private function describe(array $uses): string
    {
        return implode(', ', array_map(fn (array $use) => "#{$use['id']} {$use['column']}", $uses));
    }
}
