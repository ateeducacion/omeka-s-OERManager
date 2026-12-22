import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { canAddAxis, MAX_AXES } from '../../asset/js/core/axisLimit.js';

test('a REA with three axes or more takes no other', () => {
    assert.equal(canAddAxis(0), true);
    assert.equal(canAddAxis(2), true);
    assert.equal(canAddAxis(3), false);
    assert.equal(canAddAxis(7), false);
});

test('the limit is the one the server enforces', () => {
    const php = readFileSync(new URL('../../src/Service/RecatalogService.php', import.meta.url), 'utf8');
    assert.equal(Number(php.match(/MAX_AXES = (\d+);/)[1]), MAX_AXES);
});
