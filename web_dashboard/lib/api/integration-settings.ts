import { api } from "./client";
import type { ApiSuccessResponse } from "./types";

export type IntegrationSettings = {
  seo_provider: "none" | "serpapi" | "google_cse" | string;
  has_serpapi_key: boolean;
  serpapi_key_source: "settings" | "env" | "none" | string;
  has_google_cse_key: boolean;
  has_google_cse_cx: boolean;
  google_cse_cx: string | null;
  has_xai_api_key: boolean;
  xai_api_key_source: "settings" | "env" | "none" | string;
  xai_model: string;
  xai_base_url: string;
  env_fallback_enabled: boolean;
};

export type UpdateIntegrationSettingsPayload = {
  seo_provider?: "none" | "serpapi" | "google_cse";
  serpapi_key?: string;
  clear_serpapi_key?: boolean;
  google_cse_key?: string;
  clear_google_cse_key?: boolean;
  google_cse_cx?: string | null;
  xai_api_key?: string;
  clear_xai_api_key?: boolean;
  xai_model?: string | null;
  xai_base_url?: string | null;
};

export async function fetchIntegrationSettings(): Promise<IntegrationSettings> {
  const { data } = await api.get<ApiSuccessResponse<IntegrationSettings>>("/settings/integrations", {
    headers: { "X-Suppress-Server-Toast": "1" },
  });
  return data.data;
}

export async function updateIntegrationSettings(
  payload: UpdateIntegrationSettingsPayload,
): Promise<IntegrationSettings> {
  const { data } = await api.put<ApiSuccessResponse<IntegrationSettings>>(
    "/settings/integrations",
    payload,
    { headers: { "X-Suppress-Server-Toast": "1" } },
  );
  return data.data;
}
