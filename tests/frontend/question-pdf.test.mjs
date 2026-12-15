import test from 'node:test';
import assert from 'node:assert/strict';
import { groupQuestionPdfStimuli, questionPdfHasContent, questionPdfPageEnd } from '../../resources/js/Lib/question-pdf-pages.mjs';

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

test('trailing pale borders do not create an empty continuation page', () => {
    const image = pixels(100, 350);
    ink(image, 0, 290);
    image.data.fill(226, 340 * 100 * 4);
    assert.equal(questionPdfHasContent(image, 300), false);
});

test('a final short answer line still creates a continuation page', () => {
    const image = pixels(100, 350);
    ink(image, 320, 325);
    assert.equal(questionPdfHasContent(image, 300), true);
});


test('three consecutive questions share one stimulus while retaining order and answers', () => {
    const questions = [1, 2, 3].map(id => ({ id, stimulus: 'Bacaan bersama', prompt: `Soal ${id}`, response: { text: String(id) } }));
    assert.deepEqual(groupQuestionPdfStimuli(questions), [questions]);
});

test('different frozen images or layouts cannot be hidden as repeated stimulus', () => {
    const questions = [{ stimulus: 'Bacaan', illustration_url: '/a.png' }, { stimulus: 'Bacaan', illustration_url: '/b.png' },
        { stimulus: 'Bacaan', illustration_url: '/b.png', stimulus_text_style: { fontSize: 20 } }];
    assert.equal(groupQuestionPdfStimuli(questions).length, 3);
});

test('questions without stimuli remain independent and nonadjacent stimuli never reorder questions', () => {
    const questions = [{ id: 1 }, { id: 2 }, { id: 3, stimulus: 'A' }, { id: 4, stimulus: 'B' }, { id: 5, stimulus: 'A' }];
    assert.deepEqual(groupQuestionPdfStimuli(questions), questions.map(q => [q]));
});
