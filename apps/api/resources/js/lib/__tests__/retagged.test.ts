import { describe, expect, it } from 'vitest';

import { retagged } from '../retagged';

/**
 * A bulk tag change adds and removes; it never replaces. "Add travel to these" must leave each row's
 * other tags where they are, and a row the change does not touch must not be written at all.
 */
describe('retagged', () => {
    it('adds a tag and keeps the ones each row already has', () => {
        expect(retagged(['fuel'], ['travel'], [])).toEqual(['fuel', 'travel']);
    });

    it('takes a tag off and keeps the rest', () => {
        expect(retagged(['fuel', 'travel'], [], ['fuel'])).toEqual(['travel']);
    });

    it('adds and removes in one change', () => {
        expect(retagged(['fuel', 'work'], ['travel'], ['work'])).toEqual(['fuel', 'travel']);
    });

    it('puts a tag on once, though the row already has it', () => {
        expect(retagged(['travel', 'fuel'], ['travel'], ['fuel'])).toEqual(['travel']);
    });

    it('leaves a row the change does not touch unwritten', () => {
        expect(retagged(['travel'], ['travel'], [])).toBeNull();
        expect(retagged(['fuel'], [], ['travel'])).toBeNull();
        expect(retagged([], [], [])).toBeNull();
    });

    it('empties a row whose only tag is removed', () => {
        expect(retagged(['fuel'], [], ['fuel'])).toEqual([]);
    });
});
