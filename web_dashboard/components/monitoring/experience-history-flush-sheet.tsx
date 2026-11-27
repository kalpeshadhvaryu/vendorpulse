"use client";

import { useEffect, useMemo, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import {
  flushExperienceHistory,
  previewExperienceHistoryFlush,
  type ExperienceHistoryFlushPreview,
} from "@/lib/api/experience-monitoring";
import { getApiErrorMessage } from "@/lib/api/errors";
import type { ExperienceMonitoringTest } from "@/lib/api/types";
import { useAuthStore, useOrganizations } from "@/stores/auth-store";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { Sheet, SheetContent, SheetHeader, SheetTitle } from "@/components/ui/sheet";

type Scope = "test" | "organization";

type Props = {
  test: ExperienceMonitoringTest | null;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  defaultScope?: Scope;
};

const AGE_OPTIONS: Array<{ value: string; label: string; days: number | null }> = [
  { value: "all", label: "All history (runs + screenshots)", days: null },
  { value: "7", label: "Older than 7 days", days: 7 },
  { value: "30", label: "Older than 30 days", days: 30 },
  { value: "60", label: "Older than 60 days", days: 60 },
  { value: "90", label: "Older than 90 days", days: 90 },
];

function formatWhen(value: string | null | undefined) {
  if (!value) return "—";
  try {
    return new Date(value).toLocaleString();
  } catch {
    return value;
  }
}

function formatBytes(bytes: number) {
  if (!bytes || bytes < 1) return "0 B";
  const units = ["B", "KB", "MB", "GB"];
  let n = bytes;
  let i = 0;
  while (n >= 1024 && i < units.length - 1) {
    n /= 1024;
    i += 1;
  }
  return `${n.toFixed(i === 0 ? 0 : 1)} ${units[i]}`;
}

export function ExperienceHistoryFlushSheet({
  test,
  open,
  onOpenChange,
  defaultScope = "test",
}: Props) {
  const queryClient = useQueryClient();
  const organizationId = useAuthStore((s) => s.organizationId);
  const organizations = useOrganizations();
  const activeOrg = useMemo(
    () => organizations.find((o) => o.id === organizationId) ?? null,
    [organizations, organizationId],
  );

  const [scope, setScope] = useState<Scope>(defaultScope);
  const [ageKey, setAgeKey] = useState("30");
  const [confirmed, setConfirmed] = useState(false);

  const olderThanDays = useMemo(() => {
    const match = AGE_OPTIONS.find((o) => o.value === ageKey);
    return match?.days ?? null;
  }, [ageKey]);

  useEffect(() => {
    if (!open) return;
    setScope(test ? defaultScope : "organization");
    setAgeKey("30");
    setConfirmed(false);
  }, [open, test, defaultScope]);

  const canUseOrgScope = Boolean(organizationId);
  const effectiveScope: Scope = scope === "test" && test ? "test" : "organization";
  const previewEnabled =
    open && (effectiveScope === "organization" ? canUseOrgScope : Boolean(test?.id));

  const previewQuery = useQuery({
    queryKey: [
      "experience-history-flush-preview",
      effectiveScope,
      test?.id ?? null,
      organizationId,
      olderThanDays,
    ],
    queryFn: () =>
      previewExperienceHistoryFlush({
        testId: effectiveScope === "test" ? test?.id : null,
        olderThanDays,
      }),
    enabled: previewEnabled,
  });

  const preview: ExperienceHistoryFlushPreview | undefined = previewQuery.data;

  const mutation = useMutation({
    mutationFn: () =>
      flushExperienceHistory({
        testId: effectiveScope === "test" ? test?.id : null,
        olderThanDays,
      }),
    onSuccess: (result) => {
      toast.success(
        `Deleted ${result.deleted_runs.toLocaleString()} run(s) and ${result.deleted_screenshots.toLocaleString()} screenshot(s)`,
      );
      void queryClient.invalidateQueries({ queryKey: ["experience-monitoring-tests"] });
      void queryClient.invalidateQueries({ queryKey: ["experience-monitoring-test"] });
      void queryClient.invalidateQueries({ queryKey: ["experience-monitoring-runs"] });
      void queryClient.invalidateQueries({ queryKey: ["experience-monitoring-metrics"] });
      void queryClient.invalidateQueries({ queryKey: ["experience-monitoring-screenshots"] });
      void queryClient.invalidateQueries({ queryKey: ["experience-monitoring-report"] });
      void queryClient.invalidateQueries({ queryKey: ["experience-history-flush-preview"] });
      onOpenChange(false);
    },
    onError: (e) => toast.error(getApiErrorMessage(e)),
  });

  return (
    <Sheet open={open} onOpenChange={onOpenChange}>
      <SheetContent side="right" className="flex h-full w-full max-w-full flex-col border-l p-0 sm:max-w-md">
        <SheetHeader className="border-b border-border/60 px-4 pb-3 pt-2 pr-10 text-left">
          <SheetTitle>Clear experience history</SheetTitle>
          <p className="text-xs text-muted-foreground">
            This removes run history <strong>and screenshot files</strong>. It is separate from uptime
            Monitoring log cleanup. Tests themselves are not deleted.
          </p>
        </SheetHeader>

        <div className="flex flex-1 flex-col gap-4 overflow-y-auto p-4">
          <div className="space-y-2">
            <Label>Scope</Label>
            <div className="grid gap-2">
              <label className="flex cursor-pointer items-start gap-2 rounded-lg border border-border/70 px-3 py-2 text-sm">
                <input
                  type="radio"
                  className="mt-1"
                  checked={effectiveScope === "test"}
                  disabled={!test}
                  onChange={() => setScope("test")}
                />
                <span>
                  <span className="font-medium">This experience test</span>
                  <span className="mt-0.5 block text-xs text-muted-foreground">
                    {test ? test.name : "Open from a test to enable"}
                  </span>
                </span>
              </label>
              <label className="flex cursor-pointer items-start gap-2 rounded-lg border border-border/70 px-3 py-2 text-sm">
                <input
                  type="radio"
                  className="mt-1"
                  checked={effectiveScope === "organization"}
                  disabled={!canUseOrgScope}
                  onChange={() => setScope("organization")}
                />
                <span>
                  <span className="font-medium">Entire organization</span>
                  <span className="mt-0.5 block text-xs text-muted-foreground">
                    {canUseOrgScope
                      ? activeOrg?.name ?? "Active organization"
                      : "Select an organization first (not All organizations)"}
                  </span>
                </span>
              </label>
            </div>
          </div>

          <div className="space-y-2">
            <Label htmlFor="exp-flush-age">What to delete</Label>
            <select
              id="exp-flush-age"
              className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
              value={ageKey}
              onChange={(e) => {
                setAgeKey(e.target.value);
                setConfirmed(false);
              }}
            >
              {AGE_OPTIONS.map((opt) => (
                <option key={opt.value} value={opt.value}>
                  {opt.label}
                </option>
              ))}
            </select>
          </div>

          <div className="rounded-xl border border-border/70 bg-muted/20 p-3 text-sm">
            {previewQuery.isLoading ? (
              <p className="text-muted-foreground">Counting runs and screenshots…</p>
            ) : previewQuery.isError ? (
              <p className="text-destructive">{getApiErrorMessage(previewQuery.error)}</p>
            ) : preview ? (
              <dl className="grid grid-cols-2 gap-x-3 gap-y-2">
                <div>
                  <dt className="text-[11px] uppercase tracking-wide text-muted-foreground">Runs now</dt>
                  <dd className="text-lg font-semibold tabular-nums">
                    {preview.total_runs.toLocaleString()}
                  </dd>
                </div>
                <div>
                  <dt className="text-[11px] uppercase tracking-wide text-muted-foreground">Will delete runs</dt>
                  <dd className="text-lg font-semibold tabular-nums text-red-600 dark:text-red-400">
                    {preview.will_delete_runs.toLocaleString()}
                  </dd>
                </div>
                <div>
                  <dt className="text-[11px] uppercase tracking-wide text-muted-foreground">Screenshots now</dt>
                  <dd className="text-lg font-semibold tabular-nums">
                    {preview.total_screenshots.toLocaleString()}
                  </dd>
                </div>
                <div>
                  <dt className="text-[11px] uppercase tracking-wide text-muted-foreground">Delete screenshots</dt>
                  <dd className="text-lg font-semibold tabular-nums text-red-600 dark:text-red-400">
                    {preview.will_delete_screenshots.toLocaleString()}
                  </dd>
                </div>
                <div className="col-span-2">
                  <dt className="text-[11px] uppercase tracking-wide text-muted-foreground">
                    Screenshot disk to free
                  </dt>
                  <dd className="text-base font-semibold tabular-nums">
                    {formatBytes(preview.will_delete_screenshot_bytes)}
                  </dd>
                </div>
                <div>
                  <dt className="text-[11px] uppercase tracking-wide text-muted-foreground">Will keep runs</dt>
                  <dd className="text-lg font-semibold tabular-nums text-teal-700 dark:text-teal-400">
                    {preview.will_keep_runs.toLocaleString()}
                  </dd>
                </div>
                <div className="col-span-2 border-t border-border/50 pt-2 text-xs text-muted-foreground">
                  Oldest: {formatWhen(preview.oldest_at)}
                  <br />
                  Newest: {formatWhen(preview.newest_at)}
                  {preview.cutoff_at ? (
                    <>
                      <br />
                      Cutoff: {formatWhen(preview.cutoff_at)}
                    </>
                  ) : null}
                </div>
              </dl>
            ) : (
              <p className="text-muted-foreground">No preview available.</p>
            )}
          </div>

          <label className="flex items-start gap-2 text-sm">
            <input
              type="checkbox"
              className="mt-1"
              checked={confirmed}
              onChange={(e) => setConfirmed(e.target.checked)}
              disabled={!preview || preview.will_delete_runs === 0}
            />
            <span>
              I understand this permanently deletes{" "}
              <strong>{preview?.will_delete_runs.toLocaleString() ?? "0"}</strong> run(s) and{" "}
              <strong>{preview?.will_delete_screenshots.toLocaleString() ?? "0"}</strong> screenshot
              file(s)
              {effectiveScope === "organization" ? " for this organization" : " for this test"}.
            </span>
          </label>
        </div>

        <div className="flex flex-wrap justify-end gap-2 border-t border-border/60 p-4">
          <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
            Cancel
          </Button>
          <Button
            type="button"
            variant="destructive"
            disabled={
              !preview ||
              preview.will_delete_runs === 0 ||
              !confirmed ||
              mutation.isPending ||
              (effectiveScope === "organization" && !canUseOrgScope) ||
              (effectiveScope === "test" && !test)
            }
            onClick={() => mutation.mutate()}
          >
            {mutation.isPending
              ? "Deleting…"
              : `Delete ${preview?.will_delete_runs.toLocaleString() ?? "0"} run(s)`}
          </Button>
        </div>
      </SheetContent>
    </Sheet>
  );
}
