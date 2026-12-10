"use client";

import { useEffect, useMemo, useRef, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import {
  Loader2,
  Maximize2,
  MessageCircle,
  Minimize2,
  Pin,
  PinOff,
  Plus,
  RotateCcw,
  SendHorizontal,
  Sparkles,
  Trash2,
  X,
} from "lucide-react";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import {
  askOrgChat,
  createAiChatThread,
  deleteAiChatThread,
  fetchAiAssistStatus,
  fetchAiChatThread,
  fetchAiChatThreads,
  forceDeleteAiChatThread,
  restoreAiChatThread,
  updateAiChatThread,
  type AiChatThreadSummary,
  type OrgChatMessage,
} from "@/lib/api/ai-assist";
import { getApiErrorMessage } from "@/lib/api/errors";
import { useAuthStore, useOrganizations } from "@/stores/auth-store";
import { cn } from "@/lib/utils";

/** Offset from the bottom-right corner of the viewport. */
type CornerOffset = { right: number; bottom: number };

const STORAGE_KEY = "vendorpulse.global-chatbot.corner.v2";
const FAB_SIZE = 56;
const EDGE = 16;
const THREADS_KEY = ["ai-chat-threads"] as const;
const TRASH_KEY = ["ai-chat-threads-trash"] as const;
const TRASH_DAYS = 30;

const COLORS = {
  header: "linear-gradient(120deg, #0f172a 0%, #1e293b 70%, #334155 140%)",
  fab: "linear-gradient(145deg, #0f172a, #1d4ed8)",
  accent: "#2563eb",
  accentHover: "#1d4ed8",
  userBubble: "#1e293b",
};

function clamp(n: number, min: number, max: number) {
  return Math.min(max, Math.max(min, n));
}

function defaultOffset(): CornerOffset {
  return { right: EDGE, bottom: EDGE };
}

function clampOffset(pos: CornerOffset): CornerOffset {
  if (typeof window === "undefined") return pos;
  const maxRight = Math.max(EDGE, window.innerWidth - FAB_SIZE - EDGE);
  const maxBottom = Math.max(EDGE, window.innerHeight - FAB_SIZE - EDGE);
  return {
    right: clamp(Number.isFinite(pos.right) ? pos.right : EDGE, EDGE, maxRight),
    bottom: clamp(Number.isFinite(pos.bottom) ? pos.bottom : EDGE, EDGE, maxBottom),
  };
}

function loadOffset(): CornerOffset {
  if (typeof window === "undefined") return defaultOffset();
  try {
    window.localStorage.removeItem("vendorpulse.global-chatbot.position");
    const raw = window.localStorage.getItem(STORAGE_KEY);
    if (!raw) return defaultOffset();
    return clampOffset(JSON.parse(raw) as CornerOffset);
  } catch {
    return defaultOffset();
  }
}

function saveOffset(pos: CornerOffset) {
  try {
    window.localStorage.setItem(STORAGE_KEY, JSON.stringify(clampOffset(pos)));
  } catch {
    // ignore
  }
}

function formatThreadTime(value: string | null | undefined) {
  if (!value) return "";
  try {
    return new Date(value).toLocaleString(undefined, {
      month: "short",
      day: "numeric",
      hour: "numeric",
      minute: "2-digit",
    });
  } catch {
    return "";
  }
}

export function GlobalOrgChatbot() {
  const queryClient = useQueryClient();
  const organizationId = useAuthStore((s) => s.organizationId);
  const organizations = useOrganizations();
  const activeOrg = useMemo(
    () => organizations.find((o) => o.id === organizationId) ?? null,
    [organizations, organizationId],
  );

  const [open, setOpen] = useState(false);
  const [expanded, setExpanded] = useState(false);
  const [sidebarTab, setSidebarTab] = useState<"chats" | "trash">("chats");
  const [input, setInput] = useState("");
  const [messages, setMessages] = useState<OrgChatMessage[]>([]);
  const [threadId, setThreadId] = useState<string | null>(null);
  const [threadTitle, setThreadTitle] = useState("New chat");
  const [offset, setOffset] = useState<CornerOffset>(defaultOffset);
  const [dragging, setDragging] = useState(false);
  const [ready, setReady] = useState(false);
  const dragOrigin = useRef({ pointerX: 0, pointerY: 0, right: 0, bottom: 0 });
  const dragMoved = useRef(false);
  const endRef = useRef<HTMLDivElement | null>(null);

  const statusQuery = useQuery({
    queryKey: ["ai-assist-status"],
    queryFn: fetchAiAssistStatus,
    enabled: open,
    staleTime: 60_000,
  });

  const threadsQuery = useQuery({
    queryKey: [...THREADS_KEY, organizationId ?? "all"],
    queryFn: () => fetchAiChatThreads(false),
    enabled: open,
    staleTime: 15_000,
  });

  const trashQuery = useQuery({
    queryKey: [...TRASH_KEY, organizationId ?? "all"],
    queryFn: () => fetchAiChatThreads(true),
    enabled: open && (expanded || sidebarTab === "trash"),
    staleTime: 15_000,
  });

  const chatMutation = useMutation({
    mutationFn: askOrgChat,
    onSuccess: (data) => {
      setMessages((prev) => [...prev, { role: "assistant", content: data.reply }]);
      if (data.thread_id) setThreadId(data.thread_id);
      if (data.thread?.title) setThreadTitle(data.thread.title);
      void queryClient.invalidateQueries({ queryKey: THREADS_KEY });
    },
    onError: (error) => {
      setMessages((prev) => {
        if (prev.length === 0) return prev;
        const last = prev[prev.length - 1];
        if (last?.role === "user") return prev.slice(0, -1);
        return prev;
      });
      toast.error(getApiErrorMessage(error));
    },
  });

  const pinMutation = useMutation({
    mutationFn: ({ id, pinned }: { id: string; pinned: boolean }) =>
      updateAiChatThread(id, { pinned }),
    onSuccess: () => void queryClient.invalidateQueries({ queryKey: THREADS_KEY }),
    onError: (error) => toast.error(getApiErrorMessage(error)),
  });

  const deleteMutation = useMutation({
    mutationFn: deleteAiChatThread,
    onSuccess: (data, deletedId) => {
      if (threadId === deletedId) startNewChat();
      toast.success(`Moved to trash · permanently deleted after ${data.trash_retention_days} days`);
      void queryClient.invalidateQueries({ queryKey: THREADS_KEY });
      void queryClient.invalidateQueries({ queryKey: TRASH_KEY });
    },
    onError: (error) => toast.error(getApiErrorMessage(error)),
  });

  const restoreMutation = useMutation({
    mutationFn: restoreAiChatThread,
    onSuccess: () => {
      toast.success("Chat restored");
      void queryClient.invalidateQueries({ queryKey: THREADS_KEY });
      void queryClient.invalidateQueries({ queryKey: TRASH_KEY });
    },
    onError: (error) => toast.error(getApiErrorMessage(error)),
  });

  const forceDeleteMutation = useMutation({
    mutationFn: forceDeleteAiChatThread,
    onSuccess: () => {
      toast.success("Chat permanently deleted");
      void queryClient.invalidateQueries({ queryKey: TRASH_KEY });
    },
    onError: (error) => toast.error(getApiErrorMessage(error)),
  });

  const createMutation = useMutation({
    mutationFn: () => createAiChatThread(),
    onSuccess: (thread) => {
      setThreadId(thread.id);
      setThreadTitle(thread.title);
      setMessages([]);
      setInput("");
      setSidebarTab("chats");
      void queryClient.invalidateQueries({ queryKey: THREADS_KEY });
    },
    onError: (error) => toast.error(getApiErrorMessage(error)),
  });

  useEffect(() => {
    setOffset(loadOffset());
    setReady(true);
  }, []);

  useEffect(() => {
    const onResize = () => {
      setOffset((current) => {
        const next = clampOffset(current);
        saveOffset(next);
        return next;
      });
    };
    window.addEventListener("resize", onResize);
    return () => window.removeEventListener("resize", onResize);
  }, []);

  useEffect(() => {
    void queryClient.invalidateQueries({ queryKey: THREADS_KEY });
    void queryClient.invalidateQueries({ queryKey: TRASH_KEY });
  }, [organizationId, queryClient]);

  useEffect(() => {
    endRef.current?.scrollIntoView({ behavior: "smooth" });
  }, [messages, open, expanded, chatMutation.isPending]);

  useEffect(() => {
    if (!dragging || expanded) return;

    const onMove = (event: PointerEvent) => {
      const dx = event.clientX - dragOrigin.current.pointerX;
      const dy = event.clientY - dragOrigin.current.pointerY;
      if (Math.abs(dx) > 3 || Math.abs(dy) > 3) dragMoved.current = true;
      setOffset(
        clampOffset({
          right: dragOrigin.current.right - dx,
          bottom: dragOrigin.current.bottom - dy,
        }),
      );
    };

    const onUp = () => {
      setDragging(false);
      setOffset((current) => {
        const next = clampOffset(current);
        saveOffset(next);
        return next;
      });
    };

    window.addEventListener("pointermove", onMove);
    window.addEventListener("pointerup", onUp);
    return () => {
      window.removeEventListener("pointermove", onMove);
      window.removeEventListener("pointerup", onUp);
    };
  }, [dragging, expanded]);

  function startDrag(event: React.PointerEvent) {
    if (expanded) return;
    event.preventDefault();
    dragMoved.current = false;
    dragOrigin.current = {
      pointerX: event.clientX,
      pointerY: event.clientY,
      right: offset.right,
      bottom: offset.bottom,
    };
    setDragging(true);
  }

  function toggleOpen() {
    if (dragMoved.current) return;
    setOpen((v) => {
      if (v) setExpanded(false);
      return !v;
    });
  }

  function resetToCorner() {
    const next = defaultOffset();
    setOffset(next);
    saveOffset(next);
  }

  function startNewChat() {
    setThreadId(null);
    setThreadTitle("New chat");
    setMessages([]);
    setInput("");
  }

  async function openThread(id: string) {
    try {
      const thread = await fetchAiChatThread(id);
      setThreadId(thread.id);
      setThreadTitle(thread.title);
      setMessages(
        thread.messages.map((m) => ({
          id: m.id,
          role: m.role,
          content: m.content,
        })),
      );
      setInput("");
      setSidebarTab("chats");
    } catch (error) {
      toast.error(getApiErrorMessage(error));
    }
  }

  function sendMessage() {
    const text = input.trim();
    if (!text || chatMutation.isPending) return;
    if (!statusQuery.data?.configured) {
      toast.error("Add an xAI API key in Settings → API");
      return;
    }

    const history = messages.slice(-8);
    setMessages((prev) => [...prev, { role: "user", content: text }]);
    setInput("");
    chatMutation.mutate({
      message: text,
      history,
      thread_id: threadId,
    });
  }

  const threads = threadsQuery.data?.threads ?? [];
  const trashThreads = trashQuery.data?.threads ?? [];
  const listLimit = threadsQuery.data?.meta.list_limit ?? 80;
  const trashDays = trashQuery.data?.meta.trash_retention_days ?? TRASH_DAYS;
  const pinnedThreads = threads.filter((t) => t.pinned);
  const otherThreads = threads.filter((t) => !t.pinned);

  if (!ready) return null;

  const headerBar = (
    <div
      className={cn(
        "flex items-center gap-2 px-3 py-2.5 text-white",
        !expanded && "cursor-grab active:cursor-grabbing",
      )}
      style={{ background: COLORS.header }}
      onPointerDown={startDrag}
    >
      <div className="flex h-8 w-8 items-center justify-center rounded-full bg-white/10 ring-1 ring-white/15">
        <Sparkles className="h-4 w-4 text-sky-200" />
      </div>
      <div className="min-w-0 flex-1">
        <p className="truncate text-sm font-semibold tracking-tight">{threadTitle}</p>
        <p className="truncate text-[11px] text-slate-300/90">
          {activeOrg ? `Scoped to ${activeOrg.name}` : "General chat · pick an org for live data"}
        </p>
      </div>
      {expanded ? (
        <Button
          type="button"
          size="sm"
          variant="ghost"
          className="h-8 gap-1 text-white hover:bg-white/10 hover:text-white md:hidden"
          onClick={() => startNewChat()}
          onPointerDown={(e) => e.stopPropagation()}
        >
          <Plus className="h-3.5 w-3.5" />
          New
        </Button>
      ) : null}
      <Button
        type="button"
        size="icon"
        variant="ghost"
        className="h-8 w-8 text-white/90 hover:bg-white/10 hover:text-white"
        title={expanded ? "Shrink" : "Enlarge"}
        onClick={() => setExpanded((v) => !v)}
        onPointerDown={(e) => e.stopPropagation()}
      >
        {expanded ? <Minimize2 className="h-4 w-4" /> : <Maximize2 className="h-4 w-4" />}
      </Button>
      <Button
        type="button"
        size="icon"
        variant="ghost"
        className="h-8 w-8 text-white/90 hover:bg-white/10 hover:text-white"
        onClick={() => {
          setOpen(false);
          setExpanded(false);
        }}
        onPointerDown={(e) => e.stopPropagation()}
      >
        <X className="h-4 w-4" />
      </Button>
    </div>
  );

  const chatBody = (
    <>
      <div className="flex-1 space-y-3 overflow-y-auto bg-[radial-gradient(ellipse_at_top,_rgba(37,99,235,0.07),_transparent_55%)] px-3 py-3 sm:px-4">
        {messages.length === 0 ? (
          <div className="rounded-2xl border border-slate-200/80 bg-background/80 p-4 text-sm leading-relaxed text-muted-foreground shadow-sm dark:border-slate-700/70 dark:bg-zinc-950/40">
            <p className="font-medium text-foreground">Ask anything</p>
            <p className="mt-1">
              Monitoring, vendors, invoices, SEO, security, or how VendorPulse works. Chats save
              automatically. Deleted chats stay in Trash for {trashDays} days, then are permanently
              removed.
            </p>
          </div>
        ) : null}

        {messages.map((msg, idx) => (
          <div
            key={msg.id ?? `${msg.role}-${idx}`}
            className={cn(
              "max-w-[92%] rounded-2xl px-3.5 py-2.5 text-sm leading-relaxed shadow-sm",
              msg.role === "user"
                ? "ml-auto rounded-br-md text-white"
                : "mr-auto rounded-bl-md border border-zinc-200/80 bg-zinc-50 text-zinc-900 dark:border-zinc-700/80 dark:bg-zinc-900/90 dark:text-zinc-100",
            )}
            style={msg.role === "user" ? { background: COLORS.userBubble } : undefined}
          >
            <p
              className={cn(
                "text-[10px] font-semibold uppercase tracking-wide",
                msg.role === "user" ? "text-slate-300" : "text-zinc-500 dark:text-zinc-400",
              )}
            >
              {msg.role === "user" ? "You" : "Assistant"}
            </p>
            <div className="mt-1 whitespace-pre-wrap">{msg.content}</div>
          </div>
        ))}

        {chatMutation.isPending ? (
          <div className="mr-auto flex max-w-[92%] items-center gap-2 rounded-2xl rounded-bl-md border border-zinc-200/80 bg-zinc-50 px-3.5 py-2.5 text-sm text-zinc-500 dark:border-zinc-700/80 dark:bg-zinc-900/90 dark:text-zinc-400">
            <Loader2 className="h-3.5 w-3.5 animate-spin text-blue-600" />
            Thinking…
          </div>
        ) : null}
        <div ref={endRef} />
      </div>

      <div className="border-t border-zinc-200/80 bg-background/95 p-3 dark:border-zinc-800 sm:p-4">
        <form
          className="flex items-end gap-2"
          onSubmit={(e) => {
            e.preventDefault();
            sendMessage();
          }}
        >
          <textarea
            value={input}
            onChange={(e) => setInput(e.target.value)}
            rows={expanded ? 3 : 2}
            placeholder={
              organizationId
                ? "Ask anything about this organization…"
                : "Ask anything (pick an org for live vendor/invoice data)…"
            }
            className="min-h-[48px] flex-1 resize-none rounded-2xl border border-zinc-200 bg-zinc-50 px-3.5 py-2.5 text-sm outline-none transition placeholder:text-zinc-400 focus-visible:border-blue-500/50 focus-visible:ring-2 focus-visible:ring-blue-500/20 dark:border-zinc-700 dark:bg-zinc-900/70 dark:placeholder:text-zinc-500"
            onKeyDown={(e) => {
              if (e.key === "Enter" && !e.shiftKey) {
                e.preventDefault();
                sendMessage();
              }
            }}
          />
          <Button
            type="submit"
            size="icon"
            className="h-11 w-11 shrink-0 rounded-2xl text-white"
            style={{ background: COLORS.accent }}
            disabled={chatMutation.isPending || !input.trim() || !statusQuery.data?.configured}
          >
            {chatMutation.isPending ? (
              <Loader2 className="h-4 w-4 animate-spin" />
            ) : (
              <SendHorizontal className="h-4 w-4" />
            )}
          </Button>
        </form>
        {!statusQuery.data?.configured ? (
          <p className="mt-2 text-[11px] text-muted-foreground">
            Configure xAI in Settings → API to enable chat.
          </p>
        ) : null}
      </div>
    </>
  );

  function ThreadList({ items, label }: { items: AiChatThreadSummary[]; label: string }) {
    if (items.length === 0) return null;
    return (
      <div className="space-y-1">
        <p className="px-2.5 pb-1 text-[10px] font-semibold uppercase tracking-[0.14em] text-zinc-500">
          {label}
        </p>
        {items.map((thread) => {
          const active = thread.id === threadId;
          return (
            <div
              key={thread.id}
              className={cn(
                "group flex items-start gap-0.5 rounded-xl px-1.5 py-1.5 transition",
                active
                  ? "bg-blue-600/10 ring-1 ring-blue-600/25"
                  : "hover:bg-zinc-100 dark:hover:bg-zinc-800/70",
              )}
            >
              <button
                type="button"
                className="min-w-0 flex-1 rounded-lg px-1.5 py-1 text-left"
                onClick={() => void openThread(thread.id)}
              >
                <p className="truncate text-sm font-medium text-foreground">{thread.title}</p>
                <p className="truncate text-[11px] text-zinc-500">
                  {formatThreadTime(thread.last_message_at || thread.updated_at)}
                </p>
              </button>
              <Button
                type="button"
                size="icon"
                variant="ghost"
                className="h-7 w-7 shrink-0 text-zinc-500 hover:text-blue-700"
                title={thread.pinned ? "Unpin" : "Pin"}
                onClick={() => pinMutation.mutate({ id: thread.id, pinned: !thread.pinned })}
              >
                {thread.pinned ? <PinOff className="h-3.5 w-3.5" /> : <Pin className="h-3.5 w-3.5" />}
              </Button>
              <Button
                type="button"
                size="icon"
                variant="ghost"
                className="h-7 w-7 shrink-0 text-zinc-500 hover:text-red-600"
                title={`Move to trash (${trashDays} days)`}
                onClick={() => {
                  if (
                    window.confirm(
                      `Move this chat to trash?\n\nIt will be permanently deleted after ${trashDays} days. You can restore it from Trash before then.`,
                    )
                  ) {
                    deleteMutation.mutate(thread.id);
                  }
                }}
              >
                <Trash2 className="h-3.5 w-3.5" />
              </Button>
            </div>
          );
        })}
      </div>
    );
  }

  const sidebar = (
    <div className="flex h-full w-full flex-col border-r border-zinc-200/80 bg-zinc-50/90 dark:border-zinc-800 dark:bg-zinc-950/80">
      <div className="flex items-center gap-2 border-b border-zinc-200/80 p-3 dark:border-zinc-800">
        <p className="flex-1 text-sm font-semibold tracking-tight">Chats</p>
        <Button
          type="button"
          size="sm"
          className="h-8 gap-1 text-white"
          style={{ background: COLORS.accent }}
          onClick={() => createMutation.mutate()}
          disabled={createMutation.isPending}
        >
          {createMutation.isPending ? (
            <Loader2 className="h-3.5 w-3.5 animate-spin" />
          ) : (
            <Plus className="h-3.5 w-3.5" />
          )}
          New
        </Button>
      </div>

      <div className="flex gap-1 border-b border-zinc-200/80 p-2 dark:border-zinc-800">
        <button
          type="button"
          className={cn(
            "flex-1 rounded-lg px-2 py-1.5 text-xs font-medium transition",
            sidebarTab === "chats"
              ? "bg-white text-foreground shadow-sm dark:bg-zinc-800"
              : "text-muted-foreground hover:text-foreground",
          )}
          onClick={() => setSidebarTab("chats")}
        >
          Saved
        </button>
        <button
          type="button"
          className={cn(
            "flex-1 rounded-lg px-2 py-1.5 text-xs font-medium transition",
            sidebarTab === "trash"
              ? "bg-white text-foreground shadow-sm dark:bg-zinc-800"
              : "text-muted-foreground hover:text-foreground",
          )}
          onClick={() => setSidebarTab("trash")}
        >
          Trash
        </button>
      </div>

      <div className="flex-1 space-y-4 overflow-y-auto p-2">
        {sidebarTab === "chats" ? (
          threadsQuery.isLoading ? (
            <div className="flex items-center gap-2 px-2 py-3 text-sm text-zinc-500">
              <Loader2 className="h-3.5 w-3.5 animate-spin text-blue-600" />
              Loading…
            </div>
          ) : threads.length === 0 ? (
            <p className="px-2 py-3 text-sm leading-relaxed text-zinc-500">
              No saved chats yet. Send a message and it will show up here.
            </p>
          ) : (
            <>
              <ThreadList items={pinnedThreads} label="Pinned" />
              <ThreadList items={otherThreads} label={pinnedThreads.length ? "Recent" : "Chats"} />
              <p className="px-2 text-[11px] leading-relaxed text-zinc-500">
                Showing up to {listLimit} recent chats. Deleted chats stay in Trash for {trashDays}{" "}
                days, then are permanently deleted.
              </p>
            </>
          )
        ) : trashQuery.isLoading ? (
          <div className="flex items-center gap-2 px-2 py-3 text-sm text-zinc-500">
            <Loader2 className="h-3.5 w-3.5 animate-spin text-blue-600" />
            Loading trash…
          </div>
        ) : trashThreads.length === 0 ? (
          <p className="px-2 py-3 text-sm leading-relaxed text-zinc-500">
            Trash is empty. Deleted chats are kept here for {trashDays} days before permanent
            deletion.
          </p>
        ) : (
          <div className="space-y-1">
            <p className="px-2.5 pb-1 text-[10px] font-semibold uppercase tracking-[0.14em] text-zinc-500">
              Deletes in up to {trashDays} days
            </p>
            {trashThreads.map((thread) => (
              <div
                key={thread.id}
                className="flex items-start gap-0.5 rounded-xl px-1.5 py-1.5 hover:bg-zinc-100 dark:hover:bg-zinc-800/70"
              >
                <div className="min-w-0 flex-1 px-1.5 py-1">
                  <p className="truncate text-sm font-medium text-foreground">{thread.title}</p>
                  <p className="truncate text-[11px] text-zinc-500">
                    Deleted {formatThreadTime(thread.deleted_at)}
                    {thread.permanently_deletes_at
                      ? ` · gone ${formatThreadTime(thread.permanently_deletes_at)}`
                      : ""}
                  </p>
                </div>
                <Button
                  type="button"
                  size="icon"
                  variant="ghost"
                  className="h-7 w-7 shrink-0 text-zinc-500 hover:text-blue-700"
                  title="Restore"
                  onClick={() => restoreMutation.mutate(thread.id)}
                >
                  <RotateCcw className="h-3.5 w-3.5" />
                </Button>
                <Button
                  type="button"
                  size="icon"
                  variant="ghost"
                  className="h-7 w-7 shrink-0 text-zinc-500 hover:text-red-600"
                  title="Delete forever"
                  onClick={() => {
                    if (window.confirm("Permanently delete this chat now? This cannot be undone.")) {
                      forceDeleteMutation.mutate(thread.id);
                    }
                  }}
                >
                  <Trash2 className="h-3.5 w-3.5" />
                </Button>
              </div>
            ))}
            <p className="px-2 pt-2 text-[11px] leading-relaxed text-zinc-500">
              Soft-deleted chats are permanently removed after {trashDays} days.
            </p>
          </div>
        )}
      </div>
    </div>
  );

  return (
    <div className="pointer-events-none fixed inset-0 z-[60] overflow-hidden">
      {open && expanded ? (
        <div className="pointer-events-auto absolute inset-3 flex overflow-hidden rounded-2xl border border-zinc-200/80 bg-background shadow-[0_24px_80px_rgba(0,0,0,0.35)] dark:border-zinc-700/80 sm:inset-6">
          <div className="hidden w-[280px] shrink-0 md:block lg:w-[320px]">{sidebar}</div>
          <div className="flex min-w-0 flex-1 flex-col">
            {headerBar}
            <div className="max-h-[38%] min-h-0 overflow-hidden border-b border-zinc-200/80 md:hidden dark:border-zinc-800">
              {sidebar}
            </div>
            <div className="flex min-h-0 flex-1 flex-col">{chatBody}</div>
          </div>
        </div>
      ) : null}

      <div
        className="pointer-events-auto absolute"
        style={{
          right: offset.right,
          bottom: offset.bottom,
          width: FAB_SIZE,
          height: FAB_SIZE,
        }}
      >
        {open && !expanded ? (
          <div className="absolute bottom-full right-0 mb-3 flex h-[min(580px,72vh)] w-[min(400px,calc(100vw-32px))] flex-col overflow-hidden rounded-2xl border border-zinc-200/80 bg-background/95 shadow-[0_18px_50px_rgba(0,0,0,0.28)] backdrop-blur dark:border-zinc-700/80">
            {headerBar}
            {chatBody}
          </div>
        ) : null}

        {!expanded ? (
          <button
            type="button"
            aria-label="Open VendorPulse assistant"
            title="Double-click to reset position"
            className={cn(
              "flex h-14 w-14 items-center justify-center rounded-full text-white shadow-lg shadow-slate-950/35 transition hover:scale-[1.03] active:scale-95",
              dragging ? "cursor-grabbing" : "cursor-grab",
            )}
            style={{ background: COLORS.fab }}
            onPointerDown={startDrag}
            onClick={toggleOpen}
            onDoubleClick={resetToCorner}
          >
            <MessageCircle className="h-6 w-6" />
          </button>
        ) : null}
      </div>
    </div>
  );
}
