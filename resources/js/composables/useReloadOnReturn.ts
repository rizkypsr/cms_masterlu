import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted } from 'vue';

let wentBack = false;

if (typeof window !== 'undefined') {
    window.addEventListener('popstate', () => (wentBack = true));
}

/**
 * Refreshes the given props when the admin returns to a list after filling something in elsewhere:
 * from another browser tab, or with the back button, which restores the page with its old props.
 */
export function useReloadOnReturn(only: string[]) {
    const reload = () => router.reload({ only });
    const onVisible = () => {
        if (document.visibilityState === 'visible') reload();
    };

    onMounted(() => {
        document.addEventListener('visibilitychange', onVisible);
        if (wentBack) reload();
        wentBack = false;
    });
    onBeforeUnmount(() => document.removeEventListener('visibilitychange', onVisible));
}
