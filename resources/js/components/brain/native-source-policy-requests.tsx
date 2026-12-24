import { X } from 'lucide-react';
import { useForm } from '@inertiajs/react';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import NativeSourcePolicyController from '@/actions/App/Http/Controllers/Brain/NativeSourcePolicyController';
import { Button } from '@/components/ui/button';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';

export type NativeSourcePolicyRequestData = {
    id: string;
    kind: string;
    value: string | boolean;
    sourceName: string;
};

export function NativeSourcePolicyRequests({
    requests,
    scopeId,
}: {
    requests: NativeSourcePolicyRequestData[];
    scopeId: string;
}) {
    const { t } = useTranslation();

    return (
        <section
            className="mb-4 grid max-w-xl gap-3"
            aria-label={t('brain.proposals.publishing.requests')}
        >
            <h2 className="font-medium">
                {t('brain.proposals.publishing.requests')}
            </h2>
            {requests.map((request) => (
                <RequestForm
                    key={request.id}
                    request={request}
                    scopeId={scopeId}
                />
            ))}
        </section>
    );
}

function RequestForm({
    request,
    scopeId,
}: {
    request: NativeSourcePolicyRequestData;
    scopeId: string;
}) {
    const { t } = useTranslation();
    const id = useId();
    const form = useForm({
        policy_request_id: request.id,
        scope_id: scopeId,
        accepted: false,
        source_name_confirmation: '',
    });
    const requiresName =
        request.kind === 'trust' && request.value === 'authoritative';
    const value =
        request.kind === 'sharing'
            ? t(
                  request.value
                      ? 'brain.proposals.publishing.share'
                      : 'brain.proposals.publishing.unshare',
              )
            : String(request.value);

    return (
        <form
            aria-labelledby={id}
            className="grid gap-3 rounded-md border p-4"
            noValidate
            onSubmit={(event) => {
                event.preventDefault();
                const button = (event.nativeEvent as SubmitEvent).submitter;
                form.transform((data) => ({
                    ...data,
                    accepted: button?.getAttribute('value') === 'accept',
                }));
                // The server challenges the decision and the shared dialog confirms the reviewer.
                form.patch(NativeSourcePolicyController.url(), {
                    preserveScroll: true,
                });
            }}
        >
            <h3 id={id} className="text-sm font-medium">
                {t(`brain.proposals.publishing.requestKind.${request.kind}`, {
                    value,
                })}
            </h3>
            {requiresName && (
                <Field
                    data-invalid={
                        form.errors.source_name_confirmation ? true : undefined
                    }
                >
                    <FieldLabel htmlFor={`${id}-source-name`}>
                        {t('brain.proposals.publishing.sourceName', {
                            name: request.sourceName,
                        })}
                    </FieldLabel>
                    <Input
                        id={`${id}-source-name`}
                        name="source_name_confirmation"
                        value={form.data.source_name_confirmation}
                        aria-invalid={Boolean(
                            form.errors.source_name_confirmation,
                        )}
                        aria-describedby={
                            form.errors.source_name_confirmation
                                ? `${id}-source-name-error`
                                : undefined
                        }
                        onChange={(event) =>
                            form.setData(
                                'source_name_confirmation',
                                event.target.value,
                            )
                        }
                    />
                    <FieldError id={`${id}-source-name-error`}>
                        {form.errors.source_name_confirmation}
                    </FieldError>
                </Field>
            )}
            <FieldError>{form.errors.policy_request_id}</FieldError>
            <div className="flex flex-wrap gap-2">
                <Button
                    type="submit"
                    value="reject"
                    variant="primary-outline"
                    disabled={form.processing}
                >
                    <X aria-hidden="true" />
                    {t('brain.proposals.publishing.rejectPolicy')}
                </Button>
                <Button type="submit" value="accept" disabled={form.processing}>
                    {t('brain.proposals.publishing.applyPolicy')}
                </Button>
            </div>
        </form>
    );
}
