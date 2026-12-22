import { useCallback, useEffect, useState } from 'react';
import type {
    BrainFolderNode,
    BrainTreeNode,
    OpenFolder,
} from '@/components/brain/brain-file-tree';
import { children as explorerChildren } from '@/routes/explorer';

type ChildrenPage = {
    children: BrainTreeNode[];
    next_cursor: string | null;
};

export function folderKey(sourceId: string, folder: string): string {
    return `${sourceId}:${folder}`;
}

async function fetchChildren(
    sourceId: string,
    folder: string,
    cursor: string | null,
): Promise<ChildrenPage> {
    const response = await fetch(
        explorerChildren.url({
            query: {
                source_id: sourceId,
                folder,
                ...(cursor === null ? {} : { cursor }),
            },
        }),
        {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        },
    );

    if (!response.ok) {
        throw new Error(`Children failed: ${response.status}`);
    }

    return (await response.json()) as ChildrenPage;
}

/**
 * Loads explorer folder children on expand, and opens the ancestors of the current file.
 */
export function useLazyBrainTree(
    nodes: BrainTreeNode[],
    initialOpenFolders: OpenFolder[],
): {
    openFolders: Set<string>;
    loadedChildren: Record<string, BrainTreeNode[]>;
    nextCursors: Record<string, string | null>;
    toggleFolder: (folder: BrainFolderNode, isOpen: boolean) => void;
    loadMore: (folder: BrainFolderNode) => void;
} {
    const [openFolders, setOpenFolders] = useState<Set<string>>(
        () =>
            new Set(
                initialOpenFolders.map((folder) =>
                    folderKey(folder.source_id, folder.folder),
                ),
            ),
    );
    const [loadedChildren, setLoadedChildren] = useState<
        Record<string, BrainTreeNode[]>
    >({});
    const [nextCursors, setNextCursors] = useState<
        Record<string, string | null>
    >({});

    const loadFolder = useCallback(
        async (folder: BrainFolderNode, cursor: string | null) => {
            const page = await fetchChildren(
                folder.source_id,
                folder.folder,
                cursor,
            );
            const key = folderKey(folder.source_id, folder.folder);

            setLoadedChildren((current) => ({
                ...current,
                [key]:
                    cursor === null
                        ? page.children
                        : [...(current[key] ?? []), ...page.children],
            }));
            setNextCursors((current) => ({
                ...current,
                [key]: page.next_cursor,
            }));
        },
        [],
    );

    const toggleFolder = useCallback(
        (folder: BrainFolderNode, isOpen: boolean) => {
            const key = folderKey(folder.source_id, folder.folder);

            setOpenFolders((current) => {
                const next = new Set(current);

                if (isOpen) {
                    next.add(key);
                } else {
                    next.delete(key);
                }

                return next;
            });

            if (isOpen && loadedChildren[key] === undefined) {
                void loadFolder(folder, null);
            }
        },
        [loadFolder, loadedChildren],
    );

    const loadMore = useCallback(
        (folder: BrainFolderNode) => {
            const key = folderKey(folder.source_id, folder.folder);
            const cursor = nextCursors[key] ?? null;

            if (cursor !== null) {
                void loadFolder(folder, cursor);
            }
        },
        [loadFolder, nextCursors],
    );

    useEffect(() => {
        for (const folder of initialOpenFolders) {
            const root = nodes.find(
                (node) =>
                    node.kind === 'folder' &&
                    node.source_id === folder.source_id &&
                    node.folder === folder.folder,
            );

            if (
                root?.kind === 'folder' &&
                loadedChildren[folderKey(folder.source_id, folder.folder)] ===
                    undefined
            ) {
                void loadFolder(root, null);
            }
        }
    }, [initialOpenFolders, loadFolder, loadedChildren, nodes]);

    useEffect(() => {
        for (const folder of initialOpenFolders) {
            if (folder.folder === '') {
                continue;
            }

            const parentFolder = folder.folder.includes('/')
                ? folder.folder.slice(0, folder.folder.lastIndexOf('/'))
                : '';
            const siblings =
                loadedChildren[folderKey(folder.source_id, parentFolder)] ?? [];
            const match = siblings.find(
                (child) =>
                    child.kind === 'folder' && child.folder === folder.folder,
            );

            if (
                match?.kind === 'folder' &&
                loadedChildren[folderKey(folder.source_id, folder.folder)] ===
                    undefined
            ) {
                void loadFolder(match, null);
            }
        }
    }, [initialOpenFolders, loadFolder, loadedChildren]);

    return {
        openFolders,
        loadedChildren,
        nextCursors,
        toggleFolder,
        loadMore,
    };
}
