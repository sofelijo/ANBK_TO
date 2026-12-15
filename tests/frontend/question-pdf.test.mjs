import test from 'node:test';
import assert from 'node:assert/strict';
import { questionPdfPageEnd } from '../../resources/js/Lib/question-pdf-pages.mjs';

const pixels = (width, height) => ({ width, height, data: new Uint8ClampedArray(width * height * 4).fill(255) });
const ink = (image, from, to) => {
    for (let row = from; row < to; row++) {
        image.data.fill(0, row * image.width * 4, (row + 1) * image.width * 4);
    }
};

test('short questions remain on one page without dropping rows', () => {
    assert.equal(questionPdfPageEnd(pixels(100, 250), 0, 300), 250);
});

test('long questions break in a blank band rather than through a line', () => {
    const image = pixels(100, 700);
    ink(image, 0, 700);
    image.data.fill(255, 260 * 100 * 4, 280 * 100 * 4);
    const end = questionPdfPageEnd(image, 0, 300);
    assert.ok(end >= 260 && end < 280);
});

test('tall images with no whitespace are continued across pages without losing content', () => {
    const image = pixels(100, 1001);
    ink(image, 0, image.height);
    let start = 0;
    const ranges = [];
    while (start < image.height) {
        const end = questionPdfPageEnd(image, start, 300);
        assert.ok(end > start && end - start <= 300);
        ranges.push([start, end]);
        start = end;
    }
    assert.deepEqual(ranges, [[0, 300], [300, 600], [600, 900], [900, 1001]]);
});

test('continuation pages use the correct offset when finding a later gap', () => {
    const image = pixels(100, 900);
    ink(image, 0, image.height);
    image.data.fill(255, 560 * 100 * 4, 580 * 100 * 4);
    const end = questionPdfPageEnd(image, 300, 300);
    assert.ok(end >= 560 && end < 580);
});
