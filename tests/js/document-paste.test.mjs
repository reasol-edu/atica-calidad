import { test } from 'node:test';
import assert from 'node:assert/strict';
import { levelMap, withoutNumber } from '../../assets/utils/document_paste.js';

test('the number typed at the start of a title goes', () => {
    assert.equal(withoutNumber('1. Objeto'), 'Objeto');
    assert.equal(withoutNumber('4.2 Desarrollo'), 'Desarrollo');
    assert.equal(withoutNumber('4.2. Desarrollo'), 'Desarrollo');
    assert.equal(withoutNumber('3) Alcance'), 'Alcance');
});

test('a number that is part of the title stays', () => {
    assert.equal(withoutNumber('Curso 2026'), 'Curso 2026');
    assert.equal(withoutNumber('2026: plan de centro'), '2026: plan de centro');
    assert.equal(withoutNumber('1.º de ESO'), '1.º de ESO');
    assert.equal(withoutNumber('12'), '12');
    assert.equal(withoutNumber('3 modalidades'), '3 modalidades');
});

test('the highest level found is the first one', () => {
    const word = levelMap([1, 2, 2, 3]);
    assert.deepEqual([word(1), word(2), word(3)], [2, 3, 3]);
    const low = levelMap([3, 4]);
    assert.deepEqual([low(3), low(4)], [2, 3]);
});
