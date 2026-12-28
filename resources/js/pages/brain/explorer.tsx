import { Head, router } from '@inertiajs/react';
import {
    FileCog,
    FileText,
    FolderTree,
    Pencil,
    Plus,
    Upload,
} from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import {
    FirstSourceEmptyState,
    useAddSource,
} from '@/components/brain/add-source';
import { AssetView } from '@/components/brain/asset-view';
import { BrainFileTree } from '@/components/brain/brain-file-tree';
import type {
    BrainFileNode,
    BrainTreeNode,
} from '@/components/brain/brain-file-tree';
import { ItemReader } from '@/components/brain/item-reader';
import type { Item, Section } from '@/components/brain/item-reader';
import type { Neighbourhood } from '@/components/brain/item-neighbourhood';
import {
    FirstSourceSyncStatus,
    type FirstSourceSync,
} from '@/components/brain/first-source-sync-status';
import { NativeUploadDrawer } from '@/components/brain/native-upload-drawer';
import {
    ProposeChangeDrawer,
    type ProposeChangeTarget,
} from '@/components/brain/propose-change-drawer';
import type { SourceCreationOptions } from '@/components/brain/source-form-drawer';
import { AdjacentPageLinks } from '@/components/layout/adjacent-page-links';
import type { AdjacentPages } from '@/components/layout/adjacent-page-links';
import { PageLayout } from '@/components/layout/page-layout';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useFilterBarVisit } from '@/hooks/use-filter-bar-visit';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Drawer } from '@/components/ui/drawer';
import { ScrollArea } from '@/components/ui/scroll-area';
import { useAreaLabel } from '@/hooks/use-area-label';
import AppLayout from '@/layouts/app-layout';
import { markdownToPlainText } from '@/lib/markdown-plain-text';
import { cn } from '@/lib/utils';
import {
    index as explorerIndex,
    show as explorerShow,
} from '@/routes/explorer';

const EXPLORER_CONTENT_PROPS = ['nodes', 'total', 'pagination', 'search'];

type Props = {
    nodes: BrainTreeNode[];
    total: number;
    pagination: AdjacentPages;
    search: string;
    item: Item | null;
    /** Linked neighbours for the open item; null on the index. */
    neighbourhood: Neighbourhood | null;
    hasPerimeter: boolean;
    hasSources: boolean;
    sourceCreation: SourceCreationOptions | null;
    firstSync: FirstSourceSync | null;
    /** False for guests: they read but never propose. */
    canPropose: boolean;
};

/**
 * Every file under the tree, for the search box: matching files list flat with their path.
 */
function flattenFiles(nodes: BrainTreeNode[]): BrainFileNode[] {
    return nodes.flatMap((node) =>
        node.kind === 'file' ? [node] : flattenFiles(node.children),
    );
}

/**
 * The brain as files (#253): the repositories' folders and files on the left (the shadcn
 * sidebar-11 file tree), the open file's reading view on the right. On a phone the tree shows
 * until a file is open, then the file, with the breadcrumb leading back.
 */
/** Whitespace-insensitive plain text, for comparing a summary with the body. */
function flatten(text: string): string {
    return markdownToPlainText(text).replace(/\s+/g, ' ').trim().toLowerCase();
}

/**
 * Whether the header should show the summary (#293): only when the body does not already say
 * it, as when the summary is the first paragraph.
 */
function summaryIsNew(item: Item): boolean {
    // An asset's summary is its format and size, which the asset view already shows (#315).
    if (item.asset) {
        return false;
    }

    const summary = flatten(item.summary ?? '');

    if (summary === '') {
        return false;
    }

    return !flatten(
        item.sections.map((section) => section.body).join(' '),
    ).includes(summary);
}

export default function BrainExplorer({
    nodes,
    total,
    pagination,
    search: appliedSearch,
    item,
    neighbourhood,
    hasPerimeter,
    hasSources,
    sourceCreation,
    firstSync,
    canPropose,
}: Props) {
    const { t } = useTranslation();
    const areaLabel = useAreaLabel();
    const addSource = useAddSource(sourceCreation, 'explorer');
    const [search, setSearch] = useState(appliedSearch);
    const visit = useFilterBarVisit({ only: EXPLORER_CONTENT_PROPS });
    useDebouncedServerSearch(search, appliedSearch, (value) =>
        visit({ search: value || null }),
    );
    const [proposeTarget, setProposeTarget] =
        useState<ProposeChangeTarget | null>(null);
    const [isReplaceOpen, setIsReplaceOpen] = useState(false);
    // Only native items have revisions. An upload keeps the item's trust, so the server only replaces Evidence only ones.
    const nativeRevisionId =
        item?.trust_level === 'untrusted'
            ? item.citation.revision_id
            : undefined;

    const breadcrumbs = [
        { title: t('brain.nav.explorer'), href: explorerIndex.url() },
        ...(item
            ? [{ title: item.title, href: explorerShow.url(item.stable_key) }]
            : []),
    ];

    const matchingFiles = flattenFiles(nodes);

    // Sections synced before #198 have no stored markdown: they cannot be edited from here.
    const isEditable =
        item !== null &&
        canPropose &&
        item.sections.length > 0 &&
        item.sections.every((section) => section.markdown !== null);

    const proposeItemChange = (): void => {
        if (item === null) {
            return;
        }

        setProposeTarget({
            mode: 'item',
            stableKey: item.stable_key,
            path: item.path,
            area: item.area,
            title: item.title,
            baseContentHash: item.content_hash,
            baseRevisionId: item.citation.revision_id,
            sourceId: item.citation.revision_id
                ? item.citation.source_id
                : undefined,
            markdown: item.sections
                .map((section) => section.markdown ?? '')
                .join('\n\n'),
        });
    };

    const proposeSectionChange = (section: Section): void => {
        if (
            item === null ||
            section.markdown === null ||
            section.section_hash === null
        ) {
            return;
        }

        setProposeTarget({
            mode: 'section',
            stableKey: item.stable_key,
            path: item.path,
            area: item.area,
            title: item.title,
            heading: section.heading,
            sectionAnchor: section.anchor,
            baseSectionHash: section.section_hash,
            baseRevisionId: item.citation.revision_id,
            sourceId: item.citation.revision_id
                ? item.citation.source_id
                : undefined,
            markdown: section.markdown,
        });
    };

    return (
        <AppLayout
            breadcrumbs={breadcrumbs}
            headerActions={
                <>
                    {canPropose ? (
                        <Button
                            type="button"
                            variant={addSource.action ? 'outline' : 'default'}
                            className={
                                addSource.action
                                    ? 'max-sm:w-control max-sm:px-0'
                                    : undefined
                            }
                            aria-label={t('brain.propose.newItem')}
                            onClick={() =>
                                setProposeTarget({
                                    mode: 'create',
                                    area: item?.area ?? null,
                                })
                            }
                        >
                            <Plus />
                            <span
                                className={
                                    addSource.action
                                        ? 'sr-only sm:not-sr-only'
                                        : undefined
                                }
                            >
                                {t('brain.propose.newItem')}
                            </span>
                        </Button>
                    ) : null}
                    {addSource.action}
                </>
            }
        >
            <Head title={item?.title ?? t('brain.nav.explorer')} />
            <PageLayout
                className="min-h-0"
                subheader={
                    firstSync ? (
                        <FirstSourceSyncStatus
                            key={firstSync.id}
                            sync={firstSync}
                            contentProps={EXPLORER_CONTENT_PROPS}
                        />
                    ) : undefined
                }
                filters={
                    hasPerimeter ? (
                        <FilterBar
                            isDisabled={!hasSources}
                            search={search}
                            onSearchChange={setSearch}
                            searchPlaceholder={t(
                                'brain.explorer.searchPlaceholder',
                            )}
                        />
                    ) : undefined
                }
            >
                {!hasPerimeter ? (
                    <p className="text-sm text-muted-foreground">
                        {t('brain.scope.none')}
                    </p>
                ) : !hasSources ? (
                    <FirstSourceEmptyState action={addSource.action} />
                ) : (
                    <div className="grid min-h-0 flex-1 gap-6 lg:grid-cols-[18rem_minmax(0,1fr)]">
                        <aside
                            className={cn(
                                'flex min-h-0 flex-col gap-3 lg:border-r lg:pr-4',
                                item !== null && 'hidden lg:flex',
                            )}
                        >
                            <div className="flex items-center gap-2">
                                <Badge variant="secondary" className="shrink-0">
                                    {t('brain.tree.count', {
                                        count: total,
                                        defaultValue: `${total}`,
                                    })}
                                </Badge>
                            </div>
                            <ScrollArea className="min-h-0 flex-1">
                                {appliedSearch !== '' ? (
                                    matchingFiles.length === 0 ? (
                                        <FilterBarNoResults
                                            onClearAll={() => setSearch('')}
                                            className="border-0"
                                        />
                                    ) : (
                                        <BrainFileTree
                                            nodes={matchingFiles}
                                            activeFileId={item?.id ?? null}
                                            label={t(
                                                'brain.explorer.treeLabel',
                                            )}
                                        />
                                    )
                                ) : nodes.length === 0 ? (
                                    <PageEmptyState
                                        icon={FolderTree}
                                        title={t('brain.tree.empty')}
                                        description={t(
                                            'brain.tree.emptyDescription',
                                        )}
                                        compact
                                        className="border-0"
                                    />
                                ) : (
                                    <BrainFileTree
                                        nodes={nodes}
                                        activeFileId={item?.id ?? null}
                                        label={t('brain.explorer.treeLabel')}
                                    />
                                )}
                            </ScrollArea>
                            <AdjacentPageLinks pagination={pagination} />
                        </aside>

                        <section
                            className={cn(
                                'flex min-h-0 flex-col overflow-y-auto',
                                item === null && 'hidden lg:flex',
                            )}
                        >
                            {item === null ? (
                                <PageEmptyState
                                    className="flex-1"
                                    icon={FileText}
                                    title={t('brain.explorer.pickTitle')}
                                    description={t(
                                        'brain.explorer.pickDescription',
                                    )}
                                />
                            ) : (
                                <div className="flex flex-col gap-6">
                                    {/* The file's own header (#295): fixed while the body scrolls, its actions on the right.
                                        No title: the breadcrumb is the page title (app-ui docs/page.md, #303). */}
                                    <header className="sticky top-0 z-10 flex flex-col gap-3 border-b bg-background/95 pb-4 backdrop-blur supports-[backdrop-filter]:bg-background/80">
                                        <div className="flex items-center justify-between gap-4">
                                            <div className="flex min-w-0 flex-col gap-2">
                                                <div className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                                                    <Badge variant="secondary">
                                                        {item.type}
                                                    </Badge>
                                                    <Badge variant="outline">
                                                        {areaLabel(item.area)}
                                                    </Badge>
                                                    <span>
                                                        {t(
                                                            'brain.reading.citationSource',
                                                            {
                                                                source: item
                                                                    .citation
                                                                    .source,
                                                            },
                                                        )}
                                                    </span>
                                                    <span aria-hidden="true">
                                                        ·
                                                    </span>
                                                    <span className="font-mono text-xs break-all">
                                                        {item.citation.path}
                                                    </span>
                                                    {item.has_personal_data ? (
                                                        <Badge variant="outline">
                                                            {t(
                                                                'brain.reading.containsPersonalData',
                                                            )}
                                                        </Badge>
                                                    ) : null}
                                                    {item.citation.commit ? (
                                                        <>
                                                            <span aria-hidden="true">
                                                                ·
                                                            </span>
                                                            <span className="font-mono text-xs">
                                                                {item.citation.commit.slice(
                                                                    0,
                                                                    7,
                                                                )}
                                                            </span>
                                                        </>
                                                    ) : null}
                                                </div>
                                            </div>
                                            {canPropose && isEditable ? (
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    className="shrink-0"
                                                    onClick={proposeItemChange}
                                                >
                                                    <Pencil />
                                                    {t(
                                                        'brain.propose.proposeChange',
                                                    )}
                                                </Button>
                                            ) : null}
                                            {canPropose && nativeRevisionId ? (
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    className="shrink-0"
                                                    onClick={() =>
                                                        setIsReplaceOpen(true)
                                                    }
                                                >
                                                    <Upload />
                                                    {t('brain.upload.replace')}
                                                </Button>
                                            ) : null}
                                        </div>
                                        {summaryIsNew(item) ? (
                                            <p className="text-sm text-muted-foreground">
                                                {markdownToPlainText(
                                                    item.summary ?? '',
                                                )}
                                            </p>
                                        ) : null}
                                    </header>
                                    {item.generated_blocks.map((block) => (
                                        <Alert key={block.source}>
                                            <FileCog />
                                            <AlertTitle>
                                                {t(
                                                    'brain.reading.generatedTitle',
                                                    { source: block.source },
                                                )}
                                            </AlertTitle>
                                            {block.note !== '' ? (
                                                <AlertDescription>
                                                    {block.note}
                                                </AlertDescription>
                                            ) : null}
                                        </Alert>
                                    ))}
                                    {item.asset ? (
                                        <AssetView
                                            asset={item.asset}
                                            title={item.title}
                                            sections={item.sections}
                                        />
                                    ) : (
                                        <ItemReader
                                            item={item}
                                            neighbourhood={neighbourhood}
                                            isEditable={isEditable}
                                            onProposeSection={
                                                proposeSectionChange
                                            }
                                        />
                                    )}
                                </div>
                            )}
                        </section>
                    </div>
                )}
            </PageLayout>
            {addSource.drawer}

            <Drawer
                direction="right"
                open={proposeTarget !== null}
                onOpenChange={(isOpen) => {
                    if (!isOpen) {
                        setProposeTarget(null);
                    }
                }}
            >
                <ProposeChangeDrawer
                    target={proposeTarget}
                    open={proposeTarget !== null}
                    onCancel={() => setProposeTarget(null)}
                />
            </Drawer>
            {item && nativeRevisionId ? (
                <NativeUploadDrawer
                    key={nativeRevisionId}
                    open={isReplaceOpen}
                    onClose={() => {
                        setIsReplaceOpen(false);
                        // Shows the new revision if the file was saved directly.
                        router.reload();
                    }}
                    replacement={{
                        stable_key: item.stable_key,
                        source_id: item.citation.source_id,
                        path: item.path,
                        title: item.title,
                        base_content_hash: item.content_hash,
                        base_revision_id: nativeRevisionId,
                    }}
                />
            ) : null}
        </AppLayout>
    );
}
