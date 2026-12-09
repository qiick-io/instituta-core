import { useState } from 'react';

type SlugAutofillOptions = {
    isCreate?: boolean;
    maximumLength?: number;
};

/** Suggests a slug on name changes until the user edits the slug. */
export function useSlugAutofill({
    isCreate = true,
    maximumLength,
}: SlugAutofillOptions = {}) {
    const [hasEditedSlug, setHasEditedSlug] = useState(false);

    function suggestSlug(name: string): string | undefined {
        if (!isCreate || hasEditedSlug) {
            return undefined;
        }

        return name
            .normalize('NFD')
            .replace(/\p{M}/gu, '')
            .toLowerCase()
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/^-+/, '')
            .slice(0, maximumLength)
            .replace(/-+$/, '');
    }

    return { suggestSlug, setHasEditedSlug };
}
