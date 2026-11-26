"use client";

import { useEffect, useMemo, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import {
  flushMonitoringLogs,
  previewMonitoringLogFlush,
  type MonitoringLogFlushPreview,
} from "@/lib/api/monitoring";
import { getApiErrorMessage } from "@/lib/api/errors";
import type { MonitoringCheck } from "@/lib/api/types";
import { useAuthStore, useOrganizations } from "@/stores/auth-store";
import { Button } from "@/components/ui/button";
import { Label } from "@/components/ui/label";
import { Sheet, SheetContent, SheetHeader, SheetTitle } from "@/components/ui/sheet";

type Scope = "check" | "organization";

type Props = {
  check: MonitoringCheck | null;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** When opening from history page, default to this check. */
  defaultScope?: Scope;
};

const AGE_OPTIONS: Array<{ value: string; label: string; days: number | null }> = [
  { value: "all", label: "All history", days: null },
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

export function MonitoringLogFlushSheet({
  check,
  open,
  onOpenChange,
  defaultScope = "check",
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
    setScope(check ? defaultScope : "organization");
    setAgeKey("30");
    setConfirmed(false);
  }, [open, check, defaultScope]);

  const canUseOrgScope = Boolean(organizationId);
  const effectiveScope: Scope = scope === "check" && check ? "check" : "organization";
  const previewEnabled =
    open && (effectiveScope === "organization" ? canUseOrgScope : Boolean(check?.id));

  const previewQuery = useQuery({
    queryKey: [
      "monitoring-log-flush-preview",
      effectiveScope,
      check?.id ?? null,
      organizationId,
      olderThanDays,
    ],
    queryFn: () =>
      previewMonitoringLogFlush({
        checkId: effectiveScope === "check" ? check?.id : null,
        olderThanDays,
      }),
    enabled: previewEnabled,
  });

  const preview: MonitoringLogFlushPreview | undefined = previewQuery.data;

  const mutation = useMutation({
    mutationFn: () =>
      flushMonitoringLogs({
        checkId: effectiveScope === "check" ? check?.id : null,
        olderThanDays,
      }),
    onSuccess: (result) => {
      toast.success(`Deleted ${result.deleted.toLocaleString()} log row(s)`);
      void queryClient.invalidateQueries({ queryKey: ["monitoring-checks"] });
      void queryClient.invalidateQueries({ queryKey: ["monitoring-check"] });
      void queryClient.invalidateQueries({ queryKey: ["monitoring-check-logs"] });
      void queryClient.invalidateQueries({ queryKey: ["monitoring-check-log-summary"] });
      void queryClient.invalidateQueries({ queryKey: ["monitoring-log-flush-preview"] });
      onOpenChange(false);
    },
    onError: (e) => toast.error(getApiErrorMessage(e)),
  });

  return (
    <Sheet open={open} onOpenChange={onOpenChange}>
      <SheetContent side="right" className="flex h-full w-full max-w-full flex-col border-l p-0 sm:max-w-md">
        <SheetHeader className="border-b border-border/60 px-4 pb-3 pt-2 pr-10 text-left">
          <SheetTitle>Clear monitoring history</SheetTitle>
          <p className="text-xs text-muted-foreground">
            Preview how many log rows exist and how many this action will remove. Checks themselves are not
            deleted.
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
                  checked={effectiveScope === "check"}
                  disabled={!check}
                  onChange={() => setScope("check")}
                />
                <span>
                  <span className="font-medium">This check</span>
                  <span className="mt-0.5 block text-xs text-muted-foreground">
                    {check ? check.name : "Open from a check to enable"}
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
            <Label htmlFor="flush-age">What to delete</Label>
            <select
              id="flush-age"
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
            <p className="text-[11px] text-muted-foreground">
              Auto-retention is currently {preview?.retention_days_config ?? "—"} days. This clear is immediate
              and separate from the nightly prune.
            </p>
          </div>

          <div className="rounded-xl border border-border/70 bg-muted/20 p-3 text-sm">
            {previewQuery.isLoading ? (
              <p className="text-muted-foreground">Counting logs…</p>
            ) : previewQuery.isError ? (
              <p className="text-destructive">{getApiErrorMessage(previewQuery.error)}</p>
            ) : preview ? (
              <dl className="grid grid-cols-2 gap-x-3 gap-y-2">
                <div>
                  <dt className="text-[11px] uppercase tracking-wide text-muted-foreground">Currently have</dt>
                  <dd className="text-lg font-semibold tabular-nums">
                    {preview.total_logs.toLocaleString()}
                  </dd>
                </div>
                <div>
                  <dt className="text-[11px] uppercase tracking-wide text-muted-foreground">Will delete</dt>
                  <dd className="text-lg font-semibold tabular-nums text-red-600 dark:text-red-400">
                    {preview.will_delete.toLocaleString()}
                  </dd>
                </div>
                <div>
                  <dt className="text-[11px] uppercase tracking-wide text-muted-foreground">Will keep</dt>
                  <dd className="text-lg font-semibold tabular-nums text-teal-700 dark:text-teal-400">
                    {preview.will_keep.toLocaleString()}
                  </dd>
                </div>
                <div>
                  <dt className="text-[11px] uppercase tracking-wide text-muted-foreground">Scope</dt>
                  <dd className="font-medium capitalize">{preview.scope}</dd>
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
              disabled={!preview || preview.will_delete === 0}
            />
            <span>
              I understand this permanently deletes{" "}
              <strong>{preview?.will_delete.toLocaleString() ?? "0"}</strong> monitoring log
              {preview?.will_delete === 1 ? "" : "s"}
              {effectiveScope === "organization" ? " for this organization" : " for this check"}.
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
              preview.will_delete === 0 ||
              !confirmed ||
              mutation.isPending ||
              (effectiveScope === "organization" && !canUseOrgScope) ||
              (effectiveScope === "check" && !check)
            }
            onClick={() => mutation.mutate()}
          >
            {mutation.isPending
              ? "Deleting…"
              : `Delete ${preview?.will_delete.toLocaleString() ?? "0"} log(s)`}
          </Button>
        </div>
      </SheetContent>
    </Sheet>
  );
}
