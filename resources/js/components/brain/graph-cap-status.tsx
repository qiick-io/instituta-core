import { useTranslation } from 'react-i18next';

/**
 * Tells the reader how many matching items the bounded graph is showing.
 */
export function GraphCapStatus({
    shown,
    total,
}: {
    shown: number;
    total: number;
}) {
    const { t } = useTranslation();

    if (total <= shown) {
        return null;
    }

    return (
        <p
            className="absolute bottom-3 left-3 rounded-full border bg-card/90 px-3 py-1 text-xs text-muted-foreground shadow-sm backdrop-blur"
            aria-live="polite"
        >
            {t('brain.graph.showingCap', { shown, total })}
        </p>
    );
}
