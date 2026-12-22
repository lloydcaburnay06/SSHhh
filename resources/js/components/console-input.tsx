import { type KeyboardEvent, useEffect, useMemo, useRef, useState } from 'react';
import { useToast } from '@/components/feedback';
import { api } from '@/lib/api';

/**
 * Reply bar under a live console while a command runs in a terminal on the server.
 * Typed text goes to the command as if typed over SSH (Enter is added). Hidden mode is for
 * passwords. Nothing typed here is written to the event log.
 */

/** Recognises common "waiting for an answer" endings, e.g. Laravel/Symfony, apt, npm, read -p. */
export function detectPrompt(output: string): { waiting: boolean; yesNo: boolean; secret: boolean } {
    // eslint-disable-next-line no-control-regex
    const tail = output.slice(-400).replace(/\x1b\[[0-9;?]*[A-Za-z]/g, '').replace(/\r/g, '');
    const lastLines = tail.split('\n').slice(-3).join('\n');
    const yesNo = /\((?:yes\/no|y\/n)\)|\[(?:y\/n|Y\/n|y\/N|yes\/no)\]|\byes\/no\b/i.test(lastLines);
    const secret = /(password|passphrase|token)[^\n]*:\s*$/i.test(lastLines);
    const endsWithPrompt = /(?:[?:>]\s*$)|(?:\]:?\s*$)/.test(tail) || /\n\s*>\s*$/.test(tail);
    return { waiting: yesNo || secret || endsWithPrompt, yesNo, secret };
}

export function ConsoleInput({ sessionId, output, running }: { sessionId: string | null; output: string; running: boolean }) {
    const toast = useToast();
    const [text, setText] = useState('');
    const [hidden, setHidden] = useState(false);
    const [busy, setBusy] = useState(false);
    const [stopping, setStopping] = useState(false);
    const history = useRef<string[]>([]);
    const historyPos = useRef(-1);
    const inputRef = useRef<HTMLInputElement>(null);

    const prompt = useMemo(() => detectPrompt(output), [output]);
    const active = running && sessionId !== null;

    // A password question switches to hidden typing; jump to the box when a question appears
    useEffect(() => {
        if (!active) return;
        if (prompt.secret) setHidden(true);
        if (prompt.waiting && document.activeElement?.tagName !== 'TEXTAREA') {
            inputRef.current?.focus({ preventScroll: true });
            // Phones/tablets: the console is below the commands, so bring the reply box into view
            // (after the page's own scroll to the console has finished)
            if (window.innerWidth <= 1180) {
                const t = window.setTimeout(() => inputRef.current?.closest('.console-input')?.scrollIntoView({ behavior: 'smooth', block: 'end' }), 700);
                return () => window.clearTimeout(t);
            }
        }
    }, [active, prompt.waiting, prompt.secret]);

    useEffect(() => {
        if (!running) {
            setStopping(false);
            setHidden(false);
        }
    }, [running]);

    if (!active) return null;

    const send = async (action: 'send' | 'ctrl_c' | 'ctrl_d' | 'stop', value = '') => {
        if (!sessionId) return;
        setBusy(true);
        try {
            await api.sendConsoleInput(sessionId, action, action === 'send' ? value : undefined); // the server presses Enter
            if (action === 'stop') setStopping(true);
        } catch (err) {
            toast((err as Error).message, (err as { status?: number }).status === 410 ? 'info' : 'error');
        } finally {
            setBusy(false);
            inputRef.current?.focus({ preventScroll: true });
        }
    };

    const submitText = (value: string) => {
        if (!hidden && value !== '') {
            history.current = [value, ...history.current.filter((h) => h !== value)].slice(0, 30);
        }
        historyPos.current = -1;
        setText('');
        void send('send', value);
        if (hidden && !prompt.secret) setHidden(false);
    };

    const onKey = (e: KeyboardEvent<HTMLInputElement>) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            submitText(text);
        } else if (e.ctrlKey && e.key.toLowerCase() === 'c' && !window.getSelection()?.toString() && text === '') {
            e.preventDefault();
            void send('ctrl_c');
        } else if (e.ctrlKey && e.key.toLowerCase() === 'd' && text === '') {
            e.preventDefault();
            void send('ctrl_d');
        } else if (!hidden && (e.key === 'ArrowUp' || e.key === 'ArrowDown') && history.current.length) {
            e.preventDefault();
            const max = history.current.length - 1;
            historyPos.current = e.key === 'ArrowUp' ? Math.min(max, historyPos.current + 1) : Math.max(-1, historyPos.current - 1);
            setText(historyPos.current === -1 ? '' : history.current[historyPos.current]);
        }
    };

    return (
        <div className={`console-input${prompt.waiting ? ' is-waiting' : ''}`}>
            <div className="console-input-status">
                {stopping ? (
                    <span className="console-input-hint">⏳ Stopping…</span>
                ) : prompt.waiting ? (
                    <span className="console-input-hint is-waiting">⌨ The command is waiting for your reply</span>
                ) : (
                    <span className="console-input-hint">Running — you can type if the command asks for input</span>
                )}
                <span className="console-input-keys">
                    {prompt.yesNo && (
                        <>
                            <button type="button" className="btn btn-primary btn-xs" disabled={busy} onClick={() => submitText('yes')}>
                                yes
                            </button>
                            <button type="button" className="btn btn-secondary btn-xs" disabled={busy} onClick={() => submitText('no')}>
                                no
                            </button>
                        </>
                    )}
                    {prompt.waiting && (
                        <button type="button" className="btn btn-ghost btn-xs" disabled={busy} title="Press Enter (accept the default answer)" onClick={() => submitText('')}>
                            ↵ Enter
                        </button>
                    )}
                    <button type="button" className="btn btn-ghost btn-xs" disabled={busy} title="Send Ctrl+C (interrupt)" onClick={() => void send('ctrl_c')}>
                        Ctrl+C
                    </button>
                    <button type="button" className="btn btn-danger btn-xs" disabled={busy || stopping} title="Stop the command and end the run" onClick={() => void send('stop')}>
                        ■ Stop
                    </button>
                </span>
            </div>
            <form
                className="console-input-row"
                onSubmit={(e) => {
                    e.preventDefault();
                    submitText(text);
                }}
            >
                <span className="console-input-caret">$</span>
                <input
                    ref={inputRef}
                    className="console-input-field"
                    type={hidden ? 'password' : 'text'}
                    value={text}
                    onChange={(e) => setText(e.target.value)}
                    onKeyDown={onKey}
                    placeholder={hidden ? 'Hidden input (not shown, not logged)' : 'Type a reply and press Enter…'}
                    autoComplete={hidden ? 'new-password' : 'off'}
                    autoCapitalize="off"
                    autoCorrect="off"
                    spellCheck={false}
                    maxLength={4000}
                    aria-label="Reply to the running command"
                />
                <button type="button" className="console-input-eye" title={hidden ? 'Show what I type' : 'Hide what I type (passwords)'} onClick={() => setHidden(!hidden)}>
                    {hidden ? '🙈' : '👁'}
                </button>
                <button type="submit" className="btn btn-primary btn-xs" disabled={busy}>
                    Send
                </button>
            </form>
        </div>
    );
}

/** Lines redrawn with \r (progress bars) show only their latest state. */
export function collapseCarriageReturns(text: string): string {
    if (!text.includes('\r')) return text;
    return text
        .replace(/\r\n/g, '\n')
        .split('\n')
        .map((line) => {
            const trimmed = line.replace(/\r+$/, '');
            const pos = trimmed.lastIndexOf('\r');
            return pos === -1 ? trimmed : trimmed.slice(pos + 1);
        })
        .join('\n');
}
