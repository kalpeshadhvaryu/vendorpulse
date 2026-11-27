import { api } from "./client";
import type {
  ApiListResponse,
  ApiSuccessResponse,
  ExperienceMonitoringRun,
  ExperienceMonitoringScreenshot,
  ExperienceMonitoringTest,
  ExperienceMonitoringMetricsSummary,
  ExperienceMonitoringTechnicalReport,
} from "./types";
import type { ExperienceMonitoringBrowserType } from "@/lib/experience-monitoring/browsers";

export type ExperienceMonitoringTestPayload = {
  name: string;
  login_url: string;
  login_username: string;
  login_password?: string;
  dashboard_url: string;
  interval_seconds?: number;
  browser_type?: ExperienceMonitoringBrowserType;
  timeout_ms?: number;
  concurrent_sessions?: number | null;
  configuration?: Record<string, unknown> | null;
  thresholds?: Record<string, unknown> | null;
  enabled?: boolean;
};

export async function fetchExperienceMonitoringTests(
  params: Record<string, string | number | undefined> = {},
): Promise<{ items: ExperienceMonitoringTest[]; meta?: ApiListResponse<ExperienceMonitoringTest>["meta"] }> {
  const search = new URLSearchParams();
  Object.entries(params).forEach(([k, v]) => {
    if (v === undefined || v === "") return;
    search.set(k, String(v));
  });
  const qs = search.toString();
  const { data } = await api.get<ApiListResponse<ExperienceMonitoringTest>>(
    `/experience-monitoring-tests${qs ? `?${qs}` : ""}`,
  );

  return { items: data.data, meta: data.meta };
}

export async function fetchExperienceMonitoringTest(id: string): Promise<ExperienceMonitoringTest> {
  const { data } = await api.get<ApiSuccessResponse<ExperienceMonitoringTest>>(`/experience-monitoring-tests/${id}`);
  return data.data;
}

export async function createExperienceMonitoringTest(
  payload: ExperienceMonitoringTestPayload,
): Promise<ExperienceMonitoringTest> {
  const { data } = await api.post<ApiSuccessResponse<ExperienceMonitoringTest>>(
    "/experience-monitoring-tests",
    payload,
  );

  return data.data;
}

export async function updateExperienceMonitoringTest(
  id: string,
  payload: Partial<ExperienceMonitoringTestPayload>,
): Promise<ExperienceMonitoringTest> {
  const { data } = await api.patch<ApiSuccessResponse<ExperienceMonitoringTest>>(
    `/experience-monitoring-tests/${id}`,
    payload,
  );

  return data.data;
}

export async function deleteExperienceMonitoringTest(id: string): Promise<void> {
  await api.delete(`/experience-monitoring-tests/${id}`);
}

export async function triggerExperienceMonitoringTest(id: string): Promise<void> {
  await api.post(`/experience-monitoring-tests/${id}/trigger`);
}

export async function fetchExperienceMonitoringRuns(
  testId: string,
  params: Record<string, string | number | undefined> = {},
): Promise<{ items: ExperienceMonitoringRun[]; meta?: ApiListResponse<ExperienceMonitoringRun>["meta"] }> {
  const search = new URLSearchParams();
  Object.entries(params).forEach(([k, v]) => {
    if (v === undefined || v === "") return;
    search.set(k, String(v));
  });
  const qs = search.toString();

  const { data } = await api.get<ApiListResponse<ExperienceMonitoringRun>>(
    `/experience-monitoring-tests/${testId}/runs${qs ? `?${qs}` : ""}`,
  );

  return { items: data.data, meta: data.meta };
}

export async function fetchExperienceMonitoringMetrics(
  testId: string,
  params: Record<string, string | undefined> = {},
): Promise<ExperienceMonitoringMetricsSummary> {
  const search = new URLSearchParams();
  Object.entries(params).forEach(([k, v]) => {
    if (v === undefined || v === "") return;
    search.set(k, v);
  });
  const qs = search.toString();

  const { data } = await api.get<ApiSuccessResponse<ExperienceMonitoringMetricsSummary>>(
    `/experience-monitoring-tests/${testId}/metrics${qs ? `?${qs}` : ""}`,
  );

  return data.data;
}

export async function fetchExperienceMonitoringScreenshots(
  testId: string,
  params: Record<string, string | number | undefined> = {},
): Promise<{ items: ExperienceMonitoringScreenshot[]; meta?: ApiListResponse<ExperienceMonitoringScreenshot>["meta"] }> {
  const search = new URLSearchParams();
  Object.entries(params).forEach(([k, v]) => {
    if (v === undefined || v === "") return;
    search.set(k, String(v));
  });
  const qs = search.toString();

  const { data } = await api.get<ApiListResponse<ExperienceMonitoringScreenshot>>(
    `/experience-monitoring-tests/${testId}/screenshots${qs ? `?${qs}` : ""}`,
  );

  return { items: data.data, meta: data.meta };
}

export async function fetchExperienceMonitoringReport(
  testId: string,
  params: Record<string, string | undefined> = {},
): Promise<ExperienceMonitoringTechnicalReport> {
  const search = new URLSearchParams();
  Object.entries(params).forEach(([k, v]) => {
    if (v === undefined || v === "") return;
    search.set(k, v);
  });
  const qs = search.toString();

  const { data } = await api.get<ApiSuccessResponse<ExperienceMonitoringTechnicalReport>>(
    `/experience-monitoring-tests/${testId}/report${qs ? `?${qs}` : ""}`,
  );

  return data.data;
}

export function screenshotFileUrl(screenshotId: string): string {
  return `/api/v1/experience-monitoring-screenshots/${screenshotId}/file`;
}

export type ExperienceHistoryFlushPreview = {
  scope: "test" | "organization";
  organization_id: string;
  test_id: string | null;
  test_name: string | null;
  total_runs: number;
  will_delete_runs: number;
  will_keep_runs: number;
  total_screenshots: number;
  will_delete_screenshots: number;
  will_delete_screenshot_bytes: number;
  older_than_days: number | null;
  cutoff_at: string | null;
  oldest_at: string | null;
  newest_at: string | null;
};

export type ExperienceHistoryFlushResult = {
  deleted_runs: number;
  deleted_screenshots: number;
  deleted_screenshot_bytes: number;
  preview: ExperienceHistoryFlushPreview;
};

export async function previewExperienceHistoryFlush(params: {
  testId?: string | null;
  olderThanDays?: number | null;
}): Promise<ExperienceHistoryFlushPreview> {
  const search = new URLSearchParams();
  if (params.olderThanDays != null) {
    search.set("older_than_days", String(params.olderThanDays));
  }
  const qs = search.toString();
  const path = params.testId
    ? `/experience-monitoring-tests/${params.testId}/history/flush-preview`
    : `/experience-monitoring/history/flush-preview`;
  const { data } = await api.get<ApiSuccessResponse<ExperienceHistoryFlushPreview>>(
    `${path}${qs ? `?${qs}` : ""}`,
  );
  return data.data;
}

export async function flushExperienceHistory(params: {
  testId?: string | null;
  olderThanDays?: number | null;
}): Promise<ExperienceHistoryFlushResult> {
  const body: { confirm: boolean; older_than_days?: number | null } = { confirm: true };
  body.older_than_days = params.olderThanDays ?? null;
  const path = params.testId
    ? `/experience-monitoring-tests/${params.testId}/history/flush`
    : `/experience-monitoring/history/flush`;
  const { data } = await api.post<ApiSuccessResponse<ExperienceHistoryFlushResult>>(path, body);
  return data.data;
}
