import { expect, it } from 'vite-plus/test';
import { countDeltaOf, dayValues } from './brain-stats';

it('keeps days before measuring started apart from days without a hit', () => {
    expect(dayValues(5, 2, { 3: 7 })).toEqual([null, null, 0, 7, 0]);
    expect(dayValues(2, 2, {})).toEqual([null, null]);
});

it('compares with the previous period only when there is one', () => {
    expect(countDeltaOf(5, null, null)).toBeNull();
    expect(countDeltaOf(3, 0, null)?.label).toBe('+3');
    expect(countDeltaOf(5, 4, null)).toMatchObject({
        label: '+25%',
        direction: 'up',
        tone: 'neutral',
    });
});
