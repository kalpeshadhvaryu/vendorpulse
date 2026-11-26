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
