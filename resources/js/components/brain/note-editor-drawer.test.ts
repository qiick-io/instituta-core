import { describe, expect, it } from 'vite-plus/test';
import { notePath } from './note-editor-drawer';

describe('notePath', () => {
    it('turns the title into a portable native path', () => {
        expect(notePath('Café & Déjà vu: Q1 plan')).toBe(
            'notes/cafe-deja-vu-q1-plan.md',
        );
    });

    it('falls back when the title has no letters or digits', () => {
        expect(notePath('???')).toBe('notes/note.md');
        expect(notePath('a'.repeat(150))).toBe(`notes/${'a'.repeat(100)}.md`);
    });
});
