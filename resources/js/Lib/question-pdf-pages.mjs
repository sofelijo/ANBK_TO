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

/** Ignore trailing paper, pale card borders and padding on continuation pages.
 * @param {{width: number, height: number, data: Uint8ClampedArray}} pixels
 * @param {number} start
 */
export function questionPdfHasContent(pixels, start) {
    const edge = Math.min(24, Math.floor(pixels.width / 10));
    for (let y = start; y < pixels.height; y++) {
        for (let x = edge; x < pixels.width - edge; x += 2) {
            const offset = (y * pixels.width + x) * 4;
            if (Math.min(pixels.data[offset], pixels.data[offset + 1], pixels.data[offset + 2]) < 215) return true;
        }
    }
    return false;
}

/** Group only adjacent questions whose complete frozen stimulus is identical.
 * Never reorder questions or suppress differing images, layouts or revisions.
 * @template {Record<string, any>} T
 * @param {T[]} questions
 * @returns {T[][]}
 */
export function groupQuestionPdfStimuli(questions) {
    const fields = ['stimulus', 'stimulus_text_style', 'stimulus_visual', 'stimulus_visuals',
        'illustration_url', 'secondary_illustration_url', 'additional_illustration_urls',
        'illustration_display', 'secondary_illustration_display', 'additional_illustration_displays'];
    const groups = [];
    let previous = null;
    for (const question of questions) {
        const hasStimulus = Boolean(question.stimulus || question.illustration_url || question.secondary_illustration_url
            || question.additional_illustration_urls?.length || question.stimulus_visual || question.stimulus_visuals?.length);
        const key = hasStimulus ? JSON.stringify(fields.map(field => question[field] ?? null)) : null;
        if (key !== null && key === previous) groups[groups.length - 1].push(question);
        else groups.push([question]);
        previous = key;
    }
    return groups;
}
