/** Find a blank band near the page boundary, keeping all rows when no gap exists.
 * @param {{width: number, height: number, data: Uint8ClampedArray}} pixels
 * @param {number} start
 * @param {number} maximumHeight
 */
export function questionPdfPageEnd(pixels, start, maximumHeight) {
    const limit = Math.min(pixels.height, start + maximumHeight);
    if (limit === pixels.height) return limit;
    const minimum = start + Math.floor(maximumHeight * 0.65);
    const edge = Math.min(24, Math.floor(pixels.width / 10));
    let blankRows = 0;
    for (let y = limit - 1; y >= minimum; y--) {
        let dark = 0;
        let samples = 0;
        for (let x = edge; x < pixels.width - edge; x += 2) {
            const offset = (y * pixels.width + x) * 4;
            if (Math.min(pixels.data[offset], pixels.data[offset + 1], pixels.data[offset + 2]) < 215) dark++;
            samples++;
        }
        blankRows = dark <= samples * 0.005 ? blankRows + 1 : 0;
        if (blankRows >= 8) return y + Math.floor(blankRows / 2);
    }
    return limit;
}
