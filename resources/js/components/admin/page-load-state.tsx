import { CircleAlert } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';

type PageLoadStateProps =
    | { state: 'loading'; layout: 'list' | 'grid' }
    | {
          state: 'error' | 'retrying';
          onRetry: () => void;
          description?: string;
      };

/** Render the pending or recoverable failure state inside a list or grid panel. */
export function PageLoadState(props: PageLoadStateProps) {
    const { t } = useTranslation();

    if (props.state === 'loading') {
        return (
            <div role="progressbar" aria-label={t('pageLoad.loading')}>
                {props.layout === 'grid' ? (
                    <div
                        aria-hidden="true"
                        className="grid grid-cols-2 gap-3 sm:grid-cols-[repeat(auto-fill,minmax(15rem,1fr))]"
                    >
                        {Array.from({ length: 4 }, (_, position) => (
                            <Skeleton
                                key={position}
                                className="aspect-square motion-reduce:animate-none"
                            />
                        ))}
                    </div>
                ) : (
                    <div aria-hidden="true" className="space-y-2">
                        {Array.from({ length: 5 }, (_, position) => (
                            <Skeleton
                                key={position}
                                className="h-10 motion-reduce:animate-none"
                            />
                        ))}
                    </div>
                )}
            </div>
        );
    }

    const isRetrying = props.state === 'retrying';

    return (
        <Alert role="group" variant="destructive">
            <CircleAlert aria-hidden="true" />
            <AlertTitle>{t('pageLoad.error')}</AlertTitle>
            <AlertDescription>
                <p role={isRetrying ? 'status' : 'alert'}>
                    {isRetrying
                        ? t('pageLoad.retrying')
                        : (props.description ?? t('pageLoad.description'))}
                </p>
                <Button
                    type="button"
                    variant="outline"
                    aria-disabled={isRetrying || undefined}
                    onClick={() => {
                        if (!isRetrying) {
                            props.onRetry();
                        }
                    }}
                >
                    {t('pageLoad.retry')}
                </Button>
            </AlertDescription>
        </Alert>
    );
}
