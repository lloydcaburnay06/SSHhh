import { type DragEvent, type KeyboardEvent, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useConfirm, useToast } from '@/components/feedback';
import { ModalShell } from '@/components/modal-shell';
import { api } from '@/lib/api';
import { copyText, escapeHtml } from '@/lib/format';
import type { RemoteFileContent, RemoteFileEntry } from '@/types';
import type { ModalProps, ProjectRefState } from './modals-context';
import { ErrorState, errorMessage, type LoadStatus, LoadingState, ServerModalHeader, serverSubtitle } from './server/parts';

/**
 * File manager over SFTP, limited to the project's folder on its server.
 * Browse, view, edit, upload, create, rename, delete and download. The last folder, filter and
 * sort are remembered per project for this browser tab; unsaved edits are never dropped silently.
 */

type SortKey = 'name' | 'size' | 'mtime';
type Prompt = { kind: 'file' | 'folder' | 'rename' | 'delete-folder'; entry?: RemoteFileEntry; value: string; busy: boolean; error: string };
type Editor = RemoteFileContent & { draft: string; saving: boolean };

const PAGE_SIZE = 100;

const memoryKey = (projectId: number) => `sshhh.files.${projectId}`;
function loadMemory(projectId: number): { path: string; filter: string; sort: SortKey; dir: 1 | -1 } {
    try {
        const raw = sessionStorage.getItem(memoryKey(projectId));
        if (raw) return { path: '', filter: '', sort: 'name', dir: 1, ...JSON.parse(raw) };
    } catch {
        /* storage unavailable */
    }
    return { path: '', filter: '', sort: 'name', dir: 1 };
}

export function formatSize(bytes: number | null): string {
    if (bytes === null) return '—';
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1048576) return `${(bytes / 1024).toFixed(1)} KB`;
    if (bytes < 1073741824) return `${(bytes / 1048576).toFixed(1)} MB`;
    return `${(bytes / 1073741824).toFixed(1)} GB`;
}

function formatTime(ts: number | null): string {
    if (!ts) return '—';
    return new Date(ts * 1000).toLocaleString(undefined, { year: 'numeric', month: 'short', day: '2-digit', hour: '2-digit', minute: '2-digit' });
}

function iconFor(e: RemoteFileEntry): string {
    if (e.type === 'dir') return '📁';
    if (e.type === 'link' || e.type === 'other') return '🔗';
    const ext = e.name.includes('.') ? e.name.split('.').pop()!.toLowerCase() : '';
    if (e.name.startsWith('.env')) return '🔐';
    if (['php', 'js', 'ts', 'tsx', 'jsx', 'vue', 'py', 'sh', 'css', 'scss', 'html', 'blade'].includes(ext)) return '📜';
    if (['json', 'yml', 'yaml', 'xml', 'ini', 'conf', 'toml', 'lock'].includes(ext)) return '⚙️';
    if (['png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'ico'].includes(ext)) return '🖼️';
    if (['zip', 'gz', 'tar', 'rar', '7z'].includes(ext)) return '🗜️';
    if (['log', 'txt', 'md'].includes(ext)) return '📄';
    return '📄';
}

export default function FileManagerModal({ state, onClose }: ModalProps<ProjectRefState>) {
    const { project } = state;
    const toast = useToast();
    const confirm = useConfirm();
    const remembered = useMemo(() => loadMemory(project.id), [project.id]);
    const isProd = project.environment === 'production';

    const [path, setPath] = useState(remembered.path);
    const [root, setRoot] = useState('');
    const [entries, setEntries] = useState<RemoteFileEntry[]>([]);
    const [truncated, setTruncated] = useState(false);
    const [status, setStatus] = useState<LoadStatus>('loading');
    const [error, setError] = useState('');
    const [filter, setFilter] = useState(remembered.filter);
    const [sort, setSort] = useState<SortKey>(remembered.sort);
    const [dir, setDir] = useState<1 | -1>(remembered.dir);
    const [page, setPage] = useState(1);
    const [prompt, setPrompt] = useState<Prompt | null>(null);
    const [editor, setEditor] = useState<Editor | null>(null);
    const [opening, setOpening] = useState<string | null>(null);
    const [uploading, setUploading] = useState(false);
    const [dragOver, setDragOver] = useState(false);
    const uploadRef = useRef<HTMLInputElement>(null);
    const promptRef = useRef<HTMLInputElement>(null);

    const dirty = !!editor && editor.editable && editor.draft !== editor.content;
    const latest = useRef({ dirty, prompt, uploading });
    latest.current = { dirty, prompt, uploading };

    // Remember folder, filter and sort until the tab is closed or they are cleared
    useEffect(() => {
        try {
            sessionStorage.setItem(memoryKey(project.id), JSON.stringify({ path, filter, sort, dir }));
        } catch {
            /* storage unavailable */
        }
    }, [project.id, path, filter, sort, dir]);

    const load = useCallback(
        async (target: string, quiet = false) => {
            if (!quiet) setStatus('loading');
            try {
                const res = await api.listFiles(project.id, target);
                setEntries(res.result.entries);
                setRoot(res.result.root);
                setTruncated(res.result.truncated);
                setPath(res.result.path);
                setStatus('ready');
            } catch (err) {
                // A remembered folder may have been deleted since; fall back to the project folder once
                if (target !== '' && !quiet) {
                    toast(`${errorMessage(err)} Showing the project folder instead.`, 'warning');
                    return load('', false);
                }
                setError(errorMessage(err));
                setStatus('error');
            }
        },
        [project.id, toast],
    );

    useEffect(() => {
        void load(remembered.path);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useEffect(() => setPage(1), [path, filter, sort, dir]);
    useEffect(() => {
        if (prompt) requestAnimationFrame(() => promptRef.current?.focus());
    }, [prompt?.kind, prompt?.entry?.path]); // eslint-disable-line react-hooks/exhaustive-deps

    const confirmDiscard = useCallback(
        () =>
            confirm({
                title: 'Discard unsaved changes?',
                subtitle: editor?.path,
                message: 'You edited this file but did not save it. If you leave now, <strong>your changes will be lost</strong>.',
                confirmText: 'Discard changes',
                confirmClass: 'btn-danger',
                cancelText: 'Keep editing',
                icon: '⚠️',
                iconVariant: 'warning',
                focusCancel: true,
            }),
        [confirm, editor?.path],
    );

    const requestClose = useCallback(async () => {
        const { dirty: d, prompt: p, uploading: u } = latest.current;
        if (u) {
            toast('Please wait for the upload to finish.', 'warning');
            return;
        }
        if (d && !(await confirmDiscard())) return;
        if (p && p.value.trim() !== '' && p.kind !== 'delete-folder') {
            const ok = await confirm({
                title: 'Leave without finishing?',
                message: `You started typing a name (<code>${escapeHtml(p.value)}</code>) but didn't finish. Close anyway?`,
                confirmText: 'Close',
                cancelText: 'Stay',
                icon: '⚠️',
                iconVariant: 'warning',
                focusCancel: true,
            });
            if (!ok) return;
        }
        onClose();
    }, [confirm, confirmDiscard, onClose, toast]);

    // Warn before the browser tab is closed with unsaved edits
    useEffect(() => {
        if (!dirty) return;
        const h = (e: BeforeUnloadEvent) => {
            e.preventDefault();
            e.returnValue = '';
        };
        window.addEventListener('beforeunload', h);
        return () => window.removeEventListener('beforeunload', h);
    }, [dirty]);

    const openDir = (target: string) => {
        setPrompt(null);
        void load(target);
    };

    const openFile = async (entry: RemoteFileEntry) => {
        setOpening(entry.path);
        try {
            const res = await api.readFile(project.id, entry.path);
            setEditor({ ...res.result, draft: res.result.content, saving: false });
            setPrompt(null);
        } catch (err) {
            toast(`Could not open ${entry.name}: ${errorMessage(err)}`, 'error');
        } finally {
            setOpening(null);
        }
    };

    const closeEditor = async () => {
        if (dirty && !(await confirmDiscard())) return;
        setEditor(null);
        void load(path, true);
    };

    const reloadEditor = async () => {
        if (!editor) return;
        if (dirty && !(await confirmDiscard())) return;
        try {
            const res = await api.readFile(project.id, editor.path);
            setEditor({ ...res.result, draft: res.result.content, saving: false });
            toast('Reloaded from the server.', 'info');
        } catch (err) {
            toast(errorMessage(err), 'error');
        }
    };

    const saveEditor = async () => {
        if (!editor || !dirty || editor.saving) return;
        if (isProd) {
            const ok = await confirm({
                title: 'Save to PRODUCTION?',
                subtitle: `${project.name} · ${editor.path}`,
                message: 'The change is live as soon as it is saved. The previous version is backed up to <code>~/.sshhh-backups</code> on the server first.',
                confirmText: 'Back up & save',
                confirmClass: 'btn-danger',
                icon: '💾',
                iconVariant: 'danger',
            });
            if (!ok) return;
        }
        setEditor({ ...editor, saving: true });
        try {
            const res = await api.saveFile(project.id, editor.path, editor.draft, editor.hash, editor.eol === '\r\n' ? 'crlf' : 'lf');
            // The saved text becomes the new baseline; the draft (with \n line breaks) stays as typed
            setEditor((cur) => (cur ? { ...cur, content: cur.draft, hash: res.result.hash, size: res.result.size, saving: false } : cur));
            toast(res.result.message, 'success');
        } catch (err) {
            setEditor((cur) => (cur ? { ...cur, saving: false } : cur));
            if ((err as { status?: number }).status === 409) {
                const copied = await copyText(editor.draft);
                const ok = await confirm({
                    title: 'Someone else changed this file',
                    subtitle: editor.path,
                    message:
                        escapeHtml(errorMessage(err)) +
                        (copied ? '<br><br>📋 Your version was copied to the clipboard so nothing is lost.' : ''),
                    confirmText: 'Load the server version',
                    cancelText: 'Keep my edits open',
                    icon: '⚠️',
                    iconVariant: 'warning',
                });
                if (ok) {
                    const res = await api.readFile(project.id, editor.path).catch(() => null);
                    if (res) setEditor({ ...res.result, draft: res.result.content, saving: false });
                }
            } else {
                toast('Save failed: ' + errorMessage(err), 'error');
            }
        }
    };

    const onEditorKey = (e: KeyboardEvent<HTMLTextAreaElement>) => {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
            e.preventDefault();
            void saveEditor();
            return;
        }
        if (e.key === 'Tab' && !e.shiftKey && editor) {
            // Tab inserts 4 spaces instead of leaving the editor
            e.preventDefault();
            const t = e.currentTarget;
            const { selectionStart: s, selectionEnd: end } = t;
            const next = editor.draft.slice(0, s) + '    ' + editor.draft.slice(end);
            setEditor({ ...editor, draft: next });
            requestAnimationFrame(() => t.setSelectionRange(s + 4, s + 4));
        }
    };

    const download = (entry: { path: string; name?: string }) => {
        const a = document.createElement('a');
        a.href = api.fileDownloadUrl(project.id, entry.path);
        a.download = entry.name ?? entry.path.split('/').pop() ?? 'download';
        document.body.appendChild(a);
        a.click();
        a.remove();
    };

    const doUpload = async (files: File[]) => {
        if (!files.length || uploading) return;
        const tooBig = files.find((f) => f.size > 50 * 1024 * 1024);
        if (tooBig) {
            toast(`${tooBig.name} is larger than 50 MB.`, 'error');
            return;
        }
        if (files.length > 20) {
            toast('Upload at most 20 files at a time.', 'error');
            return;
        }
        setUploading(true);
        try {
            let res;
            try {
                res = await api.uploadFiles(project.id, path, files, false);
            } catch (err) {
                if ((err as { status?: number }).status !== 409) throw err;
                const ok = await confirm({
                    title: 'Replace existing files?',
                    subtitle: `/${path}`,
                    message: escapeHtml(errorMessage(err).replace(/ Choose .*$/, '')) + '<br><br>The current files are backed up to <code>~/.sshhh-backups</code> before they are replaced.',
                    warning: isProd ? 'This is the PRODUCTION server.' : undefined,
                    confirmText: 'Replace',
                    confirmClass: 'btn-danger',
                    icon: '📤',
                    iconVariant: 'warning',
                });
                if (!ok) return;
                res = await api.uploadFiles(project.id, path, files, true);
            }
            toast(res.result.message, 'success');
            void load(path, true);
        } catch (err) {
            toast('Upload failed: ' + errorMessage(err), 'error');
        } finally {
            setUploading(false);
            if (uploadRef.current) uploadRef.current.value = '';
        }
    };

    const onDrop = (e: DragEvent) => {
        e.preventDefault();
        setDragOver(false);
        void doUpload(Array.from(e.dataTransfer.files));
    };

    const askDelete = async (entry: RemoteFileEntry) => {
        if (entry.type === 'dir') {
            setPrompt({ kind: 'delete-folder', entry, value: '', busy: false, error: '' });
            return;
        }
        const ok = await confirm({
            title: `Delete ${entry.name}?`,
            subtitle: `/${entry.path}`,
            message: 'A copy is kept in <code>~/.sshhh-backups</code> on the server (files up to 20 MB).',
            warning: isProd ? 'This is the PRODUCTION server.' : undefined,
            confirmText: 'Delete',
            confirmClass: 'btn-danger',
            icon: '🗑️',
            iconVariant: 'danger',
            focusCancel: true,
        });
        if (!ok) return;
        try {
            const res = await api.deleteFile(project.id, entry.path);
            toast(res.result.message, 'success');
            void load(path, true);
        } catch (err) {
            toast('Delete failed: ' + errorMessage(err), 'error');
        }
    };

    const submitPrompt = async () => {
        if (!prompt || prompt.busy) return;
        const value = prompt.value.trim();
        if (value === '') {
            setPrompt({ ...prompt, error: prompt.kind === 'delete-folder' ? 'Type the folder name to confirm.' : 'Enter a name.' });
            return;
        }
        if (prompt.kind !== 'delete-folder' && /[/\\]/.test(value)) {
            setPrompt({ ...prompt, error: 'Names cannot contain / or \\.' });
            return;
        }
        if (prompt.kind === 'delete-folder' && value !== prompt.entry!.name) {
            setPrompt({ ...prompt, error: `Type "${prompt.entry!.name}" exactly to confirm.` });
            return;
        }
        setPrompt({ ...prompt, busy: true, error: '' });
        try {
            let message = '';
            if (prompt.kind === 'file' || prompt.kind === 'folder') {
                const res = await api.createFile(project.id, path, value, prompt.kind);
                message = res.result.message;
                setPrompt(null);
                if (prompt.kind === 'file') {
                    await load(path, true);
                    await openFile({ name: value, path: res.result.path, type: 'file', size: 0, mtime: null, perms: null });
                    toast(message, 'success');
                    return;
                }
            } else if (prompt.kind === 'rename') {
                message = (await api.renameFile(project.id, prompt.entry!.path, value)).result.message;
            } else {
                message = (await api.deleteFile(project.id, prompt.entry!.path, value)).result.message;
            }
            setPrompt(null);
            toast(message, 'success');
            void load(path, true);
        } catch (err) {
            // Keep what was typed so it can be corrected
            setPrompt((p) => (p ? { ...p, busy: false, error: errorMessage(err) } : p));
        }
    };

    const toggleSort = (key: SortKey) => {
        if (sort === key) setDir(dir === 1 ? -1 : 1);
        else {
            setSort(key);
            setDir(key === 'name' ? 1 : -1);
        }
    };

    const visible = useMemo(() => {
        const q = filter.trim().toLowerCase();
        const list = q ? entries.filter((e) => e.name.toLowerCase().includes(q)) : entries.slice();
        list.sort((a, b) => {
            const folders = (a.type === 'dir' ? 0 : 1) - (b.type === 'dir' ? 0 : 1);
            if (folders !== 0) return folders;
            const av = sort === 'name' ? a.name.toLowerCase() : (a[sort] ?? -1);
            const bv = sort === 'name' ? b.name.toLowerCase() : (b[sort] ?? -1);
            return (av < bv ? -1 : av > bv ? 1 : 0) * dir;
        });
        return list;
    }, [entries, filter, sort, dir]);
    const pages = Math.max(1, Math.ceil(visible.length / PAGE_SIZE));
    const shown = visible.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE);

    const crumbs = path === '' ? [] : path.split('/');
    const rootName = root.split('/').filter(Boolean).pop() || root || project.remote_path || '~';
    const arrow = (key: SortKey) => (sort === key ? (dir === 1 ? ' ▲' : ' ▼') : '');
    const lineCount = editor ? editor.draft.split('\n').length : 0;

    return (
        <ModalShell className="file-manager-modal" style={{ maxWidth: 1100, width: '96%' }} labelledBy="fmTitle" onRequestClose={() => void requestClose()}>
            <ServerModalHeader icon="📁" titleId="fmTitle" title={`Files — ${project.name}`} subtitle={serverSubtitle(project)} onClose={() => void requestClose()} />

            <div className="modal-body fm-body">
                {editor ? (
                    <div className="fm-editor">
                        <div className="fm-toolbar">
                            <button type="button" className="btn btn-ghost btn-sm" onClick={() => void closeEditor()}>
                                ← Files
                            </button>
                            <div className="fm-editor-path" title={`${root}/${editor.path}`}>
                                <code>/{editor.path}</code>
                                {dirty && <span className="fm-dirty">● unsaved</span>}
                            </div>
                            <div className="fm-toolbar-actions">
                                <button type="button" className="btn btn-ghost btn-xs" onClick={() => void reloadEditor()} title="Load the file again from the server">
                                    🔄 Reload
                                </button>
                                <button type="button" className="btn btn-ghost btn-xs" onClick={() => download(editor)}>
                                    ⬇ Download
                                </button>
                                {editor.editable && (
                                    <button type="button" className="btn btn-primary btn-sm" disabled={!dirty || editor.saving} onClick={() => void saveEditor()}>
                                        {editor.saving ? '⏳ Saving…' : '💾 Save'}
                                    </button>
                                )}
                            </div>
                        </div>

                        {editor.editable ? (
                            <>
                                <textarea
                                    className="step-cmd-editor fm-textarea"
                                    spellCheck={false}
                                    autoCapitalize="off"
                                    autoCorrect="off"
                                    value={editor.draft}
                                    onChange={(e) => setEditor({ ...editor, draft: e.target.value })}
                                    onKeyDown={onEditorKey}
                                    aria-label={`Contents of ${editor.path}`}
                                />
                                <div className="fm-statusbar">
                                    <span>
                                        {lineCount} lines · {formatSize(editor.size)} · {editor.eol === '\r\n' ? 'CRLF' : 'LF'}
                                    </span>
                                    <span>Ctrl+S saves · the previous version is backed up to ~/.sshhh-backups first</span>
                                </div>
                            </>
                        ) : (
                            <div className="fm-empty">
                                <div style={{ fontSize: 30 }}>📦</div>
                                <strong>{editor.reason}</strong>
                                <span>{formatSize(editor.size)}</span>
                                <button type="button" className="btn btn-primary btn-sm" onClick={() => download(editor)}>
                                    ⬇ Download
                                </button>
                            </div>
                        )}
                    </div>
                ) : (
                    <div
                        className={`fm-browser${dragOver ? ' is-drag' : ''}`}
                        onDragOver={(e) => {
                            e.preventDefault();
                            setDragOver(true);
                        }}
                        onDragLeave={() => setDragOver(false)}
                        onDrop={onDrop}
                    >
                        <div className="fm-toolbar">
                            <nav className="fm-crumbs" aria-label="Folder">
                                <button type="button" className="fm-crumb" onClick={() => openDir('')} title={root}>
                                    🏠 {rootName}
                                </button>
                                {crumbs.map((c, i) => (
                                    <span key={i}>
                                        <span className="fm-sep">/</span>
                                        <button type="button" className="fm-crumb" onClick={() => openDir(crumbs.slice(0, i + 1).join('/'))}>
                                            {c}
                                        </button>
                                    </span>
                                ))}
                            </nav>
                            <div className="fm-toolbar-actions">
                                <div className="fm-search">
                                    <input
                                        className="search-input"
                                        placeholder="Filter this folder…"
                                        value={filter}
                                        onChange={(e) => setFilter(e.target.value)}
                                        aria-label="Filter files"
                                    />
                                    {filter && (
                                        <button type="button" className="fm-clear" onClick={() => setFilter('')} title="Clear filter">
                                            ×
                                        </button>
                                    )}
                                </div>
                                <button type="button" className="btn btn-ghost btn-xs" disabled={path === ''} onClick={() => openDir(crumbs.slice(0, -1).join('/'))} title="Up one folder">
                                    ⬆ Up
                                </button>
                                <button type="button" className="btn btn-ghost btn-xs" onClick={() => void load(path)} title="Refresh">
                                    🔄
                                </button>
                                <button type="button" className="btn btn-secondary btn-xs" onClick={() => setPrompt({ kind: 'file', value: '', busy: false, error: '' })}>
                                    + File
                                </button>
                                <button type="button" className="btn btn-secondary btn-xs" onClick={() => setPrompt({ kind: 'folder', value: '', busy: false, error: '' })}>
                                    + Folder
                                </button>
                                <button type="button" className="btn btn-primary btn-xs" disabled={uploading} onClick={() => uploadRef.current?.click()}>
                                    {uploading ? '⏳ Uploading…' : '⬆ Upload'}
                                </button>
                                <input ref={uploadRef} type="file" multiple hidden onChange={(e) => void doUpload(Array.from(e.target.files ?? []))} />
                            </div>
                        </div>

                        {prompt && (
                            <form
                                className={`fm-prompt${prompt.kind === 'delete-folder' ? ' is-danger' : ''}`}
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    void submitPrompt();
                                }}
                            >
                                <label htmlFor="fmPromptInput">
                                    {prompt.kind === 'file' && `New file in /${path}`}
                                    {prompt.kind === 'folder' && `New folder in /${path}`}
                                    {prompt.kind === 'rename' && `Rename ${prompt.entry!.name}`}
                                    {prompt.kind === 'delete-folder' && (
                                        <>
                                            Delete the folder <strong>{prompt.entry!.name}</strong> and <strong>everything inside it</strong>? Folders are not backed up. Type{' '}
                                            <code>{prompt.entry!.name}</code> to confirm.
                                        </>
                                    )}
                                </label>
                                <div className="fm-prompt-row">
                                    <input
                                        id="fmPromptInput"
                                        ref={promptRef}
                                        className={`form-control${prompt.error ? ' is-invalid' : ''}`}
                                        value={prompt.value}
                                        placeholder={prompt.kind === 'delete-folder' ? prompt.entry!.name : prompt.kind === 'folder' ? 'folder-name' : 'file-name.txt'}
                                        onChange={(e) => setPrompt({ ...prompt, value: e.target.value, error: '' })}
                                        onKeyDown={(e) => e.key === 'Escape' && (e.stopPropagation(), setPrompt(null))}
                                        autoComplete="off"
                                        spellCheck={false}
                                        aria-invalid={!!prompt.error}
                                    />
                                    <button type="submit" className={`btn btn-sm ${prompt.kind === 'delete-folder' ? 'btn-danger' : 'btn-primary'}`} disabled={prompt.busy}>
                                        {prompt.busy ? '⏳' : prompt.kind === 'delete-folder' ? 'Delete folder' : prompt.kind === 'rename' ? 'Rename' : 'Create'}
                                    </button>
                                    <button type="button" className="btn btn-ghost btn-sm" onClick={() => setPrompt(null)} disabled={prompt.busy}>
                                        Cancel
                                    </button>
                                </div>
                                {prompt.error && <div className="fm-prompt-error">⚠ {prompt.error}</div>}
                            </form>
                        )}

                        {status === 'loading' && <LoadingState title="Opening folder over SFTP…" hint="Using the project's saved SSH credentials." />}
                        {status === 'error' && (
                            <div>
                                <ErrorState heading="Could not open the folder:" message={error} />
                                <button type="button" className="btn btn-secondary btn-sm" style={{ marginTop: 10 }} onClick={() => void load('')}>
                                    Try the project folder again
                                </button>
                            </div>
                        )}

                        {status === 'ready' && (
                            <>
                                <div className="fm-table" role="table">
                                    <div className="fm-row fm-head" role="row">
                                        <button type="button" className="fm-col-name" onClick={() => toggleSort('name')}>
                                            Name{arrow('name')}
                                        </button>
                                        <button type="button" className="fm-col-size" onClick={() => toggleSort('size')}>
                                            Size{arrow('size')}
                                        </button>
                                        <button type="button" className="fm-col-time" onClick={() => toggleSort('mtime')}>
                                            Modified{arrow('mtime')}
                                        </button>
                                        <span className="fm-col-perm">Perms</span>
                                        <span className="fm-col-actions" />
                                    </div>
                                    {shown.length === 0 && (
                                        <div className="fm-empty">
                                            {filter ? (
                                                <>
                                                    No items match “{filter}”.
                                                    <button type="button" className="btn btn-ghost btn-xs" onClick={() => setFilter('')}>
                                                        Clear filter
                                                    </button>
                                                </>
                                            ) : (
                                                'This folder is empty. Drop files here to upload.'
                                            )}
                                        </div>
                                    )}
                                    {shown.map((e) => {
                                        const clickable = e.type === 'dir' || e.type === 'file';
                                        return (
                                            <div key={e.path} className="fm-row" role="row">
                                                <button
                                                    type="button"
                                                    className="fm-col-name fm-name"
                                                    disabled={!clickable || opening !== null}
                                                    onClick={() => (e.type === 'dir' ? openDir(e.path) : void openFile(e))}
                                                    title={e.type === 'link' ? 'Symlink pointing outside the project folder' : e.name}
                                                >
                                                    <span className="fm-icon">{opening === e.path ? '⏳' : iconFor(e)}</span>
                                                    <span className="fm-filename">{e.name}</span>
                                                </button>
                                                <span className="fm-col-size" data-label="Size">
                                                    {e.type === 'dir' ? '—' : formatSize(e.size)}
                                                </span>
                                                <span className="fm-col-time" data-label="Modified">
                                                    {formatTime(e.mtime)}
                                                </span>
                                                <span className="fm-col-perm" data-label="Perms">
                                                    <code>{e.perms ?? '—'}</code>
                                                </span>
                                                <span className="fm-col-actions">
                                                    {e.type === 'file' && (
                                                        <button type="button" className="icon-btn" title="Download" onClick={() => download(e)}>
                                                            ⬇
                                                        </button>
                                                    )}
                                                    <button type="button" className="icon-btn" title="Rename" onClick={() => setPrompt({ kind: 'rename', entry: e, value: e.name, busy: false, error: '' })}>
                                                        ✏️
                                                    </button>
                                                    <button type="button" className="icon-btn fm-danger" title="Delete" onClick={() => void askDelete(e)}>
                                                        🗑️
                                                    </button>
                                                </span>
                                            </div>
                                        );
                                    })}
                                </div>

                                <div className="fm-footer-info">
                                    <span>
                                        {visible.length} item{visible.length === 1 ? '' : 's'}
                                        {filter && ` matching “${filter}”`}
                                        {truncated && ' · only the first 3,000 are listed'}
                                    </span>
                                    {pages > 1 && (
                                        <span className="fm-pager">
                                            <button type="button" className="btn btn-ghost btn-xs" disabled={page <= 1} onClick={() => setPage(page - 1)}>
                                                ‹ Prev
                                            </button>
                                            Page {page} of {pages}
                                            <button type="button" className="btn btn-ghost btn-xs" disabled={page >= pages} onClick={() => setPage(page + 1)}>
                                                Next ›
                                            </button>
                                        </span>
                                    )}
                                    <span className="fm-hint">Drag files here to upload · changes are recorded in the event log</span>
                                </div>
                            </>
                        )}
                        {dragOver && <div className="fm-drop">Drop to upload to /{path}</div>}
                    </div>
                )}
            </div>
        </ModalShell>
    );
}
