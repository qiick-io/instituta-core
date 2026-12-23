/**
 * The explorer's file tree (#253), after the shadcn "sidebar-11" block ("A sidebar with a
 * collapsible file tree", https://ui.shadcn.com/blocks/sidebar#sidebar-11): a recursive Tree of
 * `SidebarMenu` items, folders as `Collapsible`s with a rotating chevron, files as menu buttons.
 * Adapted to brain data: files link to their reading view, the open file is active and its
 * folders start open, entries that are not active show their status. Folders load their
 * children on expand, ordered by path.
 */
import { Link, usePage } from '@inertiajs/react';
import {
    ChevronRight,
    FileDown,
    FileImage,
    FileText,
    Folder,
} from 'lucide-react';
import { useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import {
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarMenuSub,
} from '@/components/ui/sidebar';
import { folderKey, useLazyBrainTree } from '@/hooks/use-lazy-brain-tree';
import { show as explorerShow } from '@/routes/explorer';

export type BrainFileNode = {
    kind: 'file';
    id: string;
    name: string;
    path: string;
    stable_key: string;
    status: string;
    /** `image`, `document` (PDF) and `file` (download only) are assets (#311, #315); the rest are text items. */
    type: string;
};

export type BrainFolderNode = {
    kind: 'folder';
    name: string;
    path: string;
    source_id: string;
    folder: string;
    has_children: boolean;
    children: BrainTreeNode[];
};

export type BrainTreeNode = BrainFileNode | BrainFolderNode;

export type OpenFolder = {
    source_id: string;
    folder: string;
};

function FileEntry({
    node,
    activeFileId,
    query,
}: {
    node: BrainFileNode;
    activeFileId: string | null;
    query: Record<string, string>;
}) {
    const { t } = useTranslation();

    return (
        <SidebarMenuItem>
            <SidebarMenuButton
                asChild
                isActive={node.id === activeFileId}
                tooltip={node.path}
            >
                <Link
                    href={explorerShow.url(node.stable_key, { query })}
                    preserveScroll
                    data-tree-item=""
                >
                    {node.type === 'image' ? (
                        <FileImage />
                    ) : node.type === 'file' ? (
                        <FileDown />
                    ) : (
                        <FileText />
                    )}
                    <span>{node.name}</span>
                    {node.status !== 'active' ? (
                        <span className="ml-auto shrink-0 text-xs text-muted-foreground">
                            {t(`brain.itemStatus.${node.status}`, {
                                defaultValue: node.status,
                            })}
                        </span>
                    ) : null}
                </Link>
            </SidebarMenuButton>
        </SidebarMenuItem>
    );
}

function FolderEntry({
    node,
    activeFileId,
    query,
    openFolders,
    loadedChildren,
    nextCursors,
    onToggle,
    onLoadMore,
}: {
    node: BrainFolderNode;
    activeFileId: string | null;
    query: Record<string, string>;
    openFolders: Set<string>;
    loadedChildren: Record<string, BrainTreeNode[]>;
    nextCursors: Record<string, string | null>;
    onToggle: (folder: BrainFolderNode, isOpen: boolean) => void;
    onLoadMore: (folder: BrainFolderNode) => void;
}) {
    const { t } = useTranslation();
    const key = folderKey(node.source_id, node.folder);
    const isOpen = openFolders.has(key);
    const children = loadedChildren[key] ?? node.children;
    const nextCursor = nextCursors[key] ?? null;

    return (
        <SidebarMenuItem>
            <Collapsible
                className="group/collapsible [&[data-state=open]>button>svg:first-child]:rotate-90"
                open={isOpen}
                onOpenChange={(nextOpen) => onToggle(node, nextOpen)}
            >
                <CollapsibleTrigger asChild>
                    <SidebarMenuButton data-tree-item="">
                        <ChevronRight className="transition-transform" />
                        <Folder />
                        <span>{node.name}</span>
                    </SidebarMenuButton>
                </CollapsibleTrigger>
                <CollapsibleContent>
                    <SidebarMenuSub className="mr-0 pr-0">
                        {children.map((child) =>
                            child.kind === 'file' ? (
                                <FileEntry
                                    key={`file:${child.path}`}
                                    node={child}
                                    activeFileId={activeFileId}
                                    query={query}
                                />
                            ) : (
                                <FolderEntry
                                    key={`folder:${child.path}`}
                                    node={child}
                                    activeFileId={activeFileId}
                                    query={query}
                                    openFolders={openFolders}
                                    loadedChildren={loadedChildren}
                                    nextCursors={nextCursors}
                                    onToggle={onToggle}
                                    onLoadMore={onLoadMore}
                                />
                            ),
                        )}
                        {nextCursor !== null ? (
                            <SidebarMenuItem>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    className="w-full justify-start"
                                    onClick={() => onLoadMore(node)}
                                >
                                    {t('brain.explorer.loadMore')}
                                </Button>
                            </SidebarMenuItem>
                        ) : null}
                    </SidebarMenuSub>
                </CollapsibleContent>
            </Collapsible>
        </SidebarMenuItem>
    );
}

export function BrainFileTree({
    nodes,
    activeFileId,
    label,
    openFolders: initialOpenFolders = [],
}: {
    nodes: BrainTreeNode[];
    activeFileId: string | null;
    label: string;
    openFolders?: OpenFolder[];
}) {
    const { t } = useTranslation();
    const treeRef = useRef<HTMLElement>(null);
    const query = Object.fromEntries(
        new URLSearchParams(usePage().url.split('?')[1]),
    );
    const lazyFolders = nodes.filter(
        (node): node is BrainFolderNode => node.kind === 'folder',
    );
    const { openFolders, loadedChildren, nextCursors, toggleFolder, loadMore } =
        useLazyBrainTree(lazyFolders, initialOpenFolders);

    const moveFocus = (direction: 1 | -1): void => {
        const items = [
            ...(treeRef.current?.querySelectorAll<HTMLElement>(
                '[data-tree-item]',
            ) ?? []),
        ];
        const current = items.indexOf(document.activeElement as HTMLElement);
        const next = items[current + direction];

        next?.focus();
    };

    return (
        <nav
            ref={treeRef}
            aria-label={label}
            onKeyDown={(event) => {
                if (event.key === 'ArrowDown') {
                    event.preventDefault();
                    moveFocus(1);
                } else if (event.key === 'ArrowUp') {
                    event.preventDefault();
                    moveFocus(-1);
                } else if (event.key === 'ArrowRight') {
                    const trigger = (event.target as HTMLElement).closest(
                        '[data-slot="collapsible-trigger"]',
                    );

                    if (
                        trigger instanceof HTMLElement &&
                        trigger.getAttribute('data-state') === 'closed'
                    ) {
                        event.preventDefault();
                        trigger.click();
                    }
                } else if (event.key === 'ArrowLeft') {
                    const trigger = (event.target as HTMLElement).closest(
                        '[data-slot="collapsible-trigger"]',
                    );

                    if (
                        trigger instanceof HTMLElement &&
                        trigger.getAttribute('data-state') === 'open'
                    ) {
                        event.preventDefault();
                        trigger.click();
                    }
                }
            }}
        >
            <SidebarMenu>
                {nodes.map((node) =>
                    node.kind === 'file' ? (
                        <FileEntry
                            key={`file:${node.path}`}
                            node={node}
                            activeFileId={activeFileId}
                            query={query}
                        />
                    ) : (
                        <FolderEntry
                            key={`folder:${node.path}`}
                            node={node}
                            activeFileId={activeFileId}
                            query={query}
                            openFolders={openFolders}
                            loadedChildren={loadedChildren}
                            nextCursors={nextCursors}
                            onToggle={toggleFolder}
                            onLoadMore={loadMore}
                        />
                    ),
                )}
            </SidebarMenu>
            {nodes.length === 0 ? (
                <p className="sr-only">{t('brain.tree.empty')}</p>
            ) : null}
        </nav>
    );
}
