/**
 * Mirrors Topic3Controller::splitNumberedText: a block starts at a line that is only "N.",
 * or at "N. text" when N is the next number and the line above is blank.
 */
export const countNumberedBlocks = (text: string): number => {
    let count = 0;
    let lastNumber: number | null = null;
    let previousBlank = true;

    for (const line of text.split(/\r\n|\r|\n/)) {
        const alone = line.match(/^\s*(\d+)\.\s*$/);
        const inline = alone ? null : line.match(/^\s*(\d+)\.\s+\S/);
        const number = Number((alone ?? inline)?.[1]);

        if (alone || (inline && previousBlank && (lastNumber === null || number === lastNumber + 1))) {
            count++;
            lastNumber = number;
        }

        previousBlank = line.trim() === '';
    }

    return count;
};
