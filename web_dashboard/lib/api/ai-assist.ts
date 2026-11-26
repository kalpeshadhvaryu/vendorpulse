import { api } from "./client";
import type { ApiSuccessResponse } from "./types";

export type AiAssistStatus = {
  configured: boolean;
  provider: string;
  model: string | null;
};

export type AiFindingAssistPayload = {
  source?: "security-audit" | "on-page-seo" | "dns-check" | "vapt";
  target?: string | null;
  title: string;
  status?: string | null;
  severity?: string | null;
  category?: string | null;
  explanation?: string | null;
  suggestion?: string | null;
  evidence?: Record<string, unknown> | null;
};

export type AiFindingAssistResult = {
  suggestion: string;
  model: string;
  cached: boolean;
};

export async function fetchAiAssistStatus(): Promise<AiAssistStatus> {
  const { data } = await api.get<ApiSuccessResponse<AiAssistStatus>>("/ai/assist/status");
  return data.data;
}

export async function askAiFindingAssist(
  payload: AiFindingAssistPayload,
): Promise<AiFindingAssistResult> {
  const { data } = await api.post<ApiSuccessResponse<AiFindingAssistResult>>(
    "/ai/assist/finding",
    payload,
  );
  return data.data;
}

export type OrgChatMessage = {
  role: "user" | "assistant";
  content: string;
  id?: string;
};

export type AiChatThreadSummary = {
  id: string;
  title: string;
  organization_id: string | null;
  pinned: boolean;
  pinned_at: string | null;
  last_message_at: string | null;
  updated_at: string | null;
  created_at: string | null;
};

export type AiChatThreadDetail = AiChatThreadSummary & {
  messages: Array<OrgChatMessage & { created_at?: string | null }>;
};

export type OrgChatResult = {
  reply: string;
  model: string;
  organization: { id: string; name: string } | null;
  context_hits: Array<{ type: string; id: string; title: string; summary: string }>;
  thread_id?: string;
  thread?: AiChatThreadSummary;
};

export async function askOrgChat(payload: {
  message: string;
  history?: OrgChatMessage[];
  thread_id?: string | null;
}): Promise<OrgChatResult> {
  const { data } = await api.post<ApiSuccessResponse<OrgChatResult>>("/ai/assist/chat", payload);
  return data.data;
}

export async function fetchAiChatThreads(): Promise<AiChatThreadSummary[]> {
  const { data } = await api.get<ApiSuccessResponse<{ threads: AiChatThreadSummary[] }>>(
    "/ai/assist/threads",
  );
  return data.data.threads;
}

export async function fetchAiChatThread(threadId: string): Promise<AiChatThreadDetail> {
  const { data } = await api.get<ApiSuccessResponse<{ thread: AiChatThreadDetail }>>(
    `/ai/assist/threads/${threadId}`,
  );
  return data.data.thread;
}

export async function createAiChatThread(title?: string): Promise<AiChatThreadDetail> {
  const { data } = await api.post<ApiSuccessResponse<{ thread: AiChatThreadDetail }>>(
    "/ai/assist/threads",
    title ? { title } : {},
  );
  return data.data.thread;
}

export async function updateAiChatThread(
  threadId: string,
  payload: { title?: string; pinned?: boolean },
): Promise<AiChatThreadSummary> {
  const { data } = await api.patch<ApiSuccessResponse<{ thread: AiChatThreadSummary }>>(
    `/ai/assist/threads/${threadId}`,
    payload,
  );
  return data.data.thread;
}

export async function deleteAiChatThread(threadId: string): Promise<void> {
  await api.delete(`/ai/assist/threads/${threadId}`);
}
