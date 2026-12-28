import { FilePen, Folder, GitBranch, GitFork, Upload } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import type { SourceKind } from './source-onboarding-fields';

/** Content written straight into the scope's native store instead of a connected source. */
export type NativeContentKind = 'upload' | 'note';

const KINDS = { github: GitFork, git: GitBranch, local: Folder };

/** Offers only the source kinds configured for this instance and actor. */
export function SourceKindChooser({
    kinds,
    choose,
    onNative,
}: {
    kinds: SourceKind[];
    choose: (kind: SourceKind) => void;
    onNative?: (kind: NativeContentKind) => void;
}) {
    const { t } = useTranslation();
    const choices = [
        ...kinds.map((kind) => ({
            kind,
            Icon: KINDS[kind],
            pick: () => choose(kind),
        })),
        ...(onNative
            ? [
                  {
                      kind: 'upload',
                      Icon: Upload,
                      pick: () => onNative('upload'),
                  },
                  { kind: 'note', Icon: FilePen, pick: () => onNative('note') },
              ]
            : []),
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
