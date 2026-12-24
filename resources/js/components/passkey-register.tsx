import { usePasskeyRegister } from '@laravel/passkeys/react';
import { KeyRound } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { FormFooterActions } from '@/components/form-footer-actions';
import { Button } from '@/components/ui/button';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';

type Props = {
    onSuccess: () => void;
};

export default function PasskeyRegistration({ onSuccess }: Props) {
    const { t } = useTranslation();
    const [name, setName] = useState(() => {
        const ua = navigator.userAgent;

        const browser = [
            { pattern: /Edg|Edge/, name: 'Edge' },
            { pattern: /OPR|Opera|OPiOS/, name: 'Opera' },
            { pattern: /Firefox|FxiOS/, name: 'Firefox' },
            { pattern: /Chrome|CriOS/, name: 'Chrome' },
            { pattern: /Safari/, name: 'Safari' },
        ].find(({ pattern }) => pattern.test(ua))?.name;

        const os = [
            { pattern: /iPhone/, name: 'iPhone' },
            { pattern: /iPad|Macintosh(?=.*Mobile)/, name: 'iPad' },
            { pattern: /Android/, name: 'Android' },
            { pattern: /Mac/, name: 'Mac' },
            { pattern: /Windows/, name: 'Windows' },
        ].find(({ pattern }) => pattern.test(ua))?.name;

        return [browser, os].filter(Boolean).join(' on ') || '';
    });

    const [showForm, setShowForm] = useState(false);
    const { register, isLoading, error, isSupported } = usePasskeyRegister({
        onSuccess: () => {
            setName('');
            setShowForm(false);
            onSuccess();
        },
    });

    const handleSubmit = async (e: React.FormEvent) => {
        e.preventDefault();

        if (!name.trim()) {
            return;
        }

        await register(name);
    };

    const handleCancel = () => {
        setShowForm(false);
        setName('');
    };

    if (!isSupported) {
        return (
            <p className="text-sm text-muted-foreground" role="status">
                {t('managePasskeys.unsupported')}
            </p>
        );
    }

    if (!showForm) {
        return (
            <Button
                type="button"
                variant="outline"
                onClick={() => setShowForm(true)}
            >
                <KeyRound aria-hidden="true" />
                {t('managePasskeys.add')}
            </Button>
        );
    }

    return (
        <form onSubmit={handleSubmit} className="space-y-6" noValidate>
            <Field data-invalid={error ? true : undefined}>
                <FieldLabel htmlFor="passkey-name">
                    {t('managePasskeys.name')} *
                </FieldLabel>
                <Input
                    id="passkey-name"
                    value={name}
                    onChange={(event) => setName(event.target.value)}
                    placeholder={t('managePasskeys.namePlaceholder')}
                    required
                    autoFocus
                    aria-invalid={Boolean(error)}
                    aria-describedby={
                        error
                            ? 'passkey-name-error passkey-name-hint'
                            : 'passkey-name-hint'
                    }
                />
                <FieldDescription id="passkey-name-hint">
                    {t('settings.security.passkeyNameHint')}
                </FieldDescription>
                <FieldError id="passkey-name-error">{error}</FieldError>
            </Field>
            <FormFooterActions
                primaryLabel={t('managePasskeys.add')}
                isProcessing={isLoading}
                isPrimaryDisabled={!name.trim()}
                onCancel={handleCancel}
            />
        </form>
    );
}
