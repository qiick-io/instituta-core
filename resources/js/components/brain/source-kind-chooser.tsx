import { Folder, GitBranch, GitFork, Upload } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import type { SourceKind } from './source-onboarding-fields';

const KINDS = { github: GitFork, git: GitBranch, local: Folder };

/** Offers only the source kinds configured for this instance and actor. */
export function SourceKindChooser({
    kinds,
    choose,
    onUpload,
}: {
    kinds: SourceKind[];
    choose: (kind: SourceKind) => void;
    onUpload?: () => void;
}) {
    const { t } = useTranslation();
    const choices = [
        ...kinds.map((kind) => ({
            kind,
            Icon: KINDS[kind],
            pick: () => choose(kind),
        })),
        ...(onUpload ? [{ kind: 'upload', Icon: Upload, pick: onUpload }] : []),
    ];

    return choices.map(({ kind, Icon, pick }) => (
        <Button
            key={kind}
            type="button"
            variant="outline"
            className="h-auto min-h-12 justify-start p-3"
            onClick={pick}
        >
            <Icon aria-hidden="true" />
            <span className="grid gap-1 text-start">
                <span>{t(`brain.sources.wizard.kinds.${kind}.title`)}</span>
                <span className="text-xs whitespace-normal text-muted-foreground">
                    {t(`brain.sources.wizard.kinds.${kind}.description`)}
                </span>
            </span>
        </Button>
    ));
}
