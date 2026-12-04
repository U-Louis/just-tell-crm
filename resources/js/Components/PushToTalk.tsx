import { Button } from '@/components/ui/button';
import { MicButton } from '@/components/ui/mic-button';
import { Sheet, SheetContent, SheetHeader, SheetTitle, SheetTrigger } from '@/components/ui/sheet';
import { router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState, type PointerEvent } from 'react';
import type { SharedProps } from '../types';

const MESSAGE_KEY = 'just-tell.voice-messages';

type VoiceMessage = {
    key: string;
    text: string;
    kind: 'speech' | 'reply';
};

function readMessages(): VoiceMessage[] {
    try {
        const raw = sessionStorage.getItem(MESSAGE_KEY);
        if (!raw) {
            return [];
        }

        const parsed: unknown = JSON.parse(raw);
        if (!Array.isArray(parsed)) {
            return [];
        }

        return parsed.filter((item): item is VoiceMessage => {
            if (!item || typeof item !== 'object') {
                return false;
            }

            const message = item as Partial<VoiceMessage>;

            return (
                (message.kind === 'speech' || message.kind === 'reply') &&
                typeof message.key === 'string' &&
                typeof message.text === 'string'
            );
        });
    } catch {
        return [];
    }
}

function writeMessages(messages: VoiceMessage[]) {
    try {
        sessionStorage.setItem(MESSAGE_KEY, JSON.stringify(messages));
    } catch {
        // The panel still shows the messages for this page view.
    }
}

const MIN_HOLD_MS = 300;
const TALK_KEY = 'v';
const MIC_UNAVAILABLE = 'The microphone is unavailable.';

async function microphoneAvailable(): Promise<boolean> {
    if (!navigator.mediaDevices?.enumerateDevices) {
        return false;
    }

    try {
        const permission = await navigator.permissions.query({ name: 'microphone' });
        if (permission.state === 'denied') {
            return false;
        }
    } catch {
        // This browser does not expose the microphone permission.
    }

    try {
        const devices = await navigator.mediaDevices.enumerateDevices();

        return devices.some((device) => device.kind === 'audioinput');
    } catch {
        return false;
    }
}

export function PushToTalk() {
    const page = usePage<SharedProps>();
    const { voice, voiceStoreUrl, voiceCancelUrl, actingUser } = page.props;
    const form = useForm<{ clip: File | null }>({ clip: null });
    const [holding, setHolding] = useState(false);
    const [localMessage, setLocalMessage] = useState<string | null>(null);
    const [micUnavailable, setMicUnavailable] = useState<boolean | null>(null);
    const recorder = useRef<MediaRecorder | null>(null);
    const stream = useRef<MediaStream | null>(null);
    const chunks = useRef<Blob[]>([]);
    const pressedAt = useRef(0);
    const startedAt = useRef(0);
    const pressed = useRef(false);
    const micFailed = useRef(false);
    const keyboardHeld = useRef(false);
    const sawOpenRun = useRef(false);
    const clientToken = useRef(crypto.randomUUID());
    const stopping = useRef(false);
    const beginRef = useRef<(event?: PointerEvent<HTMLButtonElement>) => void>(() => {});
    const endRef = useRef<() => void>(() => {});
    const [stopped, setStopped] = useState(false);
    const serverBusy = form.processing || voice?.status === 'queued' || voice?.status === 'running';
    const busy = serverBusy && !stopped;
    const voiceError = voice?.status === 'failed' ? voice.result : null;
    const [messages, setMessages] = useState<VoiceMessage[]>(() => readMessages());
    const [toasts, setToasts] = useState<VoiceMessage[]>([]);
    const known = useRef(new Set(messages.map((message) => message.key)));

    useEffect(() => {
        if (!voice) {
            return;
        }

        if (voice.status === 'queued' || voice.status === 'running') {
            sawOpenRun.current = true;
            const id = window.setInterval(() => {
                router.reload({ only: ['voice'] });
            }, 2000);

            return () => window.clearInterval(id);
        }

        if (sawOpenRun.current && (voice.status === 'finished' || voice.status === 'failed' || voice.status === 'cancelled')) {
            sawOpenRun.current = false;
            router.visit(page.url, { preserveScroll: true });
        }
    }, [page.url, voice]);

    useEffect(() => {
        if (!serverBusy) {
            setStopped(false);
            stopping.current = false;
        }
    }, [serverBusy]);

    useEffect(() => {
        if (!voice) {
            return;
        }

        const additions: VoiceMessage[] = [];
        if (voice.transcript) {
            const key = `speech:${voice.id}`;
            if (!known.current.has(key)) {
                known.current.add(key);
                additions.push({ key, text: voice.transcript, kind: 'speech' });
            }
        }

        if (voice.status === 'finished' && voice.result) {
            const key = `reply:${voice.id}`;
            if (!known.current.has(key)) {
                known.current.add(key);
                additions.push({ key, text: voice.result, kind: 'reply' });
            }
        }

        if (additions.length === 0) {
            return;
        }

        setMessages((current) => {
            const next = [...current, ...additions];
            writeMessages(next);

            return next;
        });
        setToasts((current) => [...current, ...additions]);
    }, [voice]);

    function dismissToast(key: string) {
        setToasts((current) => current.filter((message) => message.key !== key));
    }

    useEffect(() => {
        let cancelled = false;

        async function refresh() {
            const available = await microphoneAvailable();
            if (cancelled) {
                return;
            }

            setMicUnavailable(!available);
            setLocalMessage(available ? null : MIC_UNAVAILABLE);
        }

        void refresh();
        navigator.mediaDevices?.addEventListener('devicechange', refresh);

        return () => {
            cancelled = true;
            navigator.mediaDevices?.removeEventListener('devicechange', refresh);
        };
    }, []);

    function stopTracks() {
        stream.current?.getTracks().forEach((track) => track.stop());
        stream.current = null;
    }

    function markUnavailable() {
        stopTracks();
        setHolding(false);
        setMicUnavailable(true);
        setLocalMessage(MIC_UNAVAILABLE);
    }

    function stopRequest() {
        if (!busy || stopping.current) {
            return;
        }

        stopping.current = true;
        const token = clientToken.current;
        clientToken.current = crypto.randomUUID();
        setStopped(true);
        router.post(voiceCancelUrl, { client_token: token }, { preserveScroll: true, preserveState: true });
    }

    async function begin(event?: PointerEvent<HTMLButtonElement>) {
        if (busy) {
            stopRequest();
            return;
        }

        if (!actingUser || pressed.current || micUnavailable !== false) {
            return;
        }

        pressed.current = true;
        pressedAt.current = Date.now();
        micFailed.current = false;
        setHolding(true);
        setLocalMessage(null);
        try {
            event?.currentTarget.setPointerCapture(event.pointerId);
        } catch {
            // The press still records if the pointer cannot be captured.
        }

        try {
            const media = await navigator.mediaDevices.getUserMedia({ audio: true });
            if (!pressed.current) {
                media.getTracks().forEach((track) => track.stop());
                return;
            }

            stream.current = media;
            const mimeType = MediaRecorder.isTypeSupported('audio/webm') ? 'audio/webm' : undefined;
            const mediaRecorder = new MediaRecorder(media, mimeType ? { mimeType } : undefined);
            chunks.current = [];
            mediaRecorder.addEventListener('dataavailable', (data) => {
                if (data.data.size > 0) {
                    chunks.current.push(data.data);
                }
            });
            mediaRecorder.start();
            recorder.current = mediaRecorder;
            startedAt.current = Date.now();
            setHolding(true);
        } catch {
            micFailed.current = true;
            markUnavailable();
        }
    }

    function end() {
        if (!pressed.current) {
            return;
        }

        const mediaRecorder = recorder.current;
        pressed.current = false;
        if (mediaRecorder === null || mediaRecorder.state === 'inactive') {
            if (micFailed.current) {
                markUnavailable();
            } else {
                stopTracks();
                setHolding(false);
            }
            micFailed.current = false;
            return;
        }

        const recordedFor = Date.now() - startedAt.current;
        mediaRecorder.addEventListener('stop', () => {
            const blob = new Blob(chunks.current, { type: mediaRecorder.mimeType || 'audio/webm' });
            recorder.current = null;
            stopTracks();
            setHolding(false);
            if (recordedFor < MIN_HOLD_MS || blob.size === 0) {
                return;
            }

            const token = clientToken.current;
            form.transform(() => ({
                clip: new File([blob], 'clip.webm', { type: blob.type || 'audio/webm' }),
                client_token: token,
            }));
            form.post(voiceStoreUrl, { forceFormData: true, preserveScroll: true });
        });
        mediaRecorder.stop();
    }

    beginRef.current = begin;
    endRef.current = end;

    useEffect(() => {
        function typing(target: EventTarget | null): boolean {
            if (!(target instanceof HTMLElement)) {
                return false;
            }

            const tag = target.tagName;

            return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || target.isContentEditable;
        }

        function onKeyDown(event: KeyboardEvent) {
            if (event.repeat || event.altKey || event.ctrlKey || event.metaKey) {
                return;
            }
            if (event.key.toLowerCase() !== TALK_KEY || typing(event.target) || pressed.current) {
                return;
            }

            event.preventDefault();
            keyboardHeld.current = true;
            beginRef.current();
        }

        function onKeyUp(event: KeyboardEvent) {
            if (event.key.toLowerCase() !== TALK_KEY || !keyboardHeld.current) {
                return;
            }

            keyboardHeld.current = false;
            event.preventDefault();
            endRef.current();
        }

        function onPointerUp() {
            if (pressed.current) {
                endRef.current();
            }
        }

        window.addEventListener('keydown', onKeyDown);
        window.addEventListener('keyup', onKeyUp);
        window.addEventListener('pointerup', onPointerUp);

        return () => {
            window.removeEventListener('keydown', onKeyDown);
            window.removeEventListener('keyup', onKeyUp);
            window.removeEventListener('pointerup', onPointerUp);
        };
    }, []);

    return (
        <div className="pointer-events-none fixed right-4 bottom-4 z-50 flex items-end gap-3" data-voice-status={voice?.status ?? 'idle'}>
            <Sheet>
                <SheetTrigger
                    render={<Button variant="outline" size="sm" className="pointer-events-auto mb-24" data-voice-messages />}
                >
                    Messages
                </SheetTrigger>
                <SheetContent side="right">
                    <SheetHeader>
                        <SheetTitle>Messages</SheetTitle>
                    </SheetHeader>
                    <div className="flex flex-1 flex-col gap-3 overflow-y-auto px-6 pb-6" data-voice-log>
                        {messages.length === 0 ? (
                            <p className="text-muted-foreground">No messages yet.</p>
                        ) : (
                            messages.map((message) => (
                                <p key={message.key} className="bg-card rounded-lg border p-3 text-sm" data-voice-log-message={message.text}>
                                    {message.text}
                                </p>
                            ))
                        )}
                    </div>
                </SheetContent>
            </Sheet>
            <div className="flex w-56 flex-col items-end gap-2">
                {toasts.map((toast) => (
                    <div
                        key={toast.key}
                        className="voice-toast bg-card w-full rounded-lg border p-3 text-sm shadow"
                        data-voice-transcript={toast.kind === 'speech' ? toast.text : undefined}
                        data-voice-result={toast.kind === 'reply' ? toast.text : undefined}
                        onAnimationEnd={() => dismissToast(toast.key)}
                    >
                        {toast.text}
                    </div>
                ))}
                <style>{toastStyles}</style>
                <MicButton
                    listening={holding}
                    loading={busy}
                    label={`Speak (${TALK_KEY})`}
                    idleCaption=""
                    errorCaption={voiceError ?? localMessage ?? undefined}
                    data-voice-button
                    data-voice-key={TALK_KEY}
                    data-voice-holding={holding ? 'true' : 'false'}
                    disabled={(!actingUser || micUnavailable !== false) && !busy}
                    aria-label={busy ? 'Stop' : undefined}
                    aria-keyshortcuts={TALK_KEY}
                    onPointerDown={begin}
                    onPointerUp={end}
                    onContextMenu={(event) => event.preventDefault()}
                />
            </div>
        </div>
    );
}

const toastStyles = `
.voice-toast {
  animation: voice-toast-rise 9s linear forwards;
}
@keyframes voice-toast-rise {
  0% { opacity: 1; transform: translateY(0); }
  55% { opacity: 1; transform: translateY(-1rem); }
  100% { opacity: 0; transform: translateY(-2.75rem); }
}
@media (prefers-reduced-motion: reduce) {
  .voice-toast {
    animation: voice-toast-fade 9s linear forwards;
  }
}
@keyframes voice-toast-fade {
  0%, 70% { opacity: 1; }
  100% { opacity: 0; }
}
`;
