import { describe, expect, it } from 'vite-plus/test';
import { precheckUpload, UPLOAD_LIMITS } from './native-upload';

function file(name: string, size = 10): File {
    return new File([new Uint8Array(size)], name);
}

describe('precheckUpload', () => {
    it('sends PDF and Office files to the connected AI', () => {
        expect(precheckUpload(file('Policy.PDF'))).toBe('extract_with_ai');
        expect(precheckUpload(file('notes.docx'))).toBe('extract_with_ai');
    });

    it('refuses other types and files over the limit before sending', () => {
        expect(precheckUpload(file('photo.png'))).toBe('unsupported_type');
        expect(precheckUpload(file('README'))).toBe('unsupported_type');
        expect(
            precheckUpload(file('big.md', UPLOAD_LIMITS.MAX_FILE_BYTES + 1)),
        ).toBe('too_large');
    });

    it('lets Markdown and text through', () => {
        expect(precheckUpload(file('notes.md'))).toBeNull();
        expect(precheckUpload(file('notes.markdown'))).toBeNull();
        expect(precheckUpload(file('notes.txt'))).toBeNull();
    });
});
