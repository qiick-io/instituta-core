import { describe, expect, it } from 'vite-plus/test';
import { precheckUpload, UPLOAD_LIMITS } from './native-upload';

function file(name: string, size = 10): File {
    return new File([new Uint8Array(size)], name);
}

describe('precheckUpload', () => {
    it('sends PDF and Office files to the connected AI', async () => {
        expect(await precheckUpload(file('Policy.PDF'))).toBe(
            'extract_with_ai',
        );
        expect(await precheckUpload(file('notes.docx'))).toBe(
            'extract_with_ai',
        );
    });

    it('refuses other types and files over the limits before sending', async () => {
        expect(await precheckUpload(file('photo.png'))).toBe(
            'unsupported_type',
        );
        expect(await precheckUpload(file('README'))).toBe('unsupported_type');
        expect(
            await precheckUpload(
                file('big.md', UPLOAD_LIMITS.MAX_FILE_BYTES + 1),
            ),
        ).toBe('too_large');
        expect(
            await precheckUpload(
                new File(
                    ['a'.repeat(UPLOAD_LIMITS.MAX_TEXT_BYTES + 1)],
                    'long.md',
                ),
            ),
        ).toBe('text_too_long');
    });

    it('counts the text as the server stores it', async () => {
        const crlf = 'a\r\n'.repeat(UPLOAD_LIMITS.MAX_TEXT_BYTES / 2 - 1);
        expect(
            await precheckUpload(new File([crlf], 'windows.txt')),
        ).toBeNull();
    });

    it('lets Markdown and text through', async () => {
        expect(await precheckUpload(file('notes.md'))).toBeNull();
        expect(await precheckUpload(file('notes.markdown'))).toBeNull();
        expect(await precheckUpload(file('notes.txt'))).toBeNull();
    });
});
