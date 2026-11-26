"use client";

import { useEffect, useRef, useState } from "react";
import Link from "next/link";
import { useMutation, useQuery } from "@tanstack/react-query";
import {
  ArrowLeft,
  Download,
  Loader2,
  LockKeyhole,
  MessageCircle,
  SendHorizontal,
  Sparkles,
  ShieldAlert,
} from "lucide-react";
import { toast } from "sonner";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Sheet, SheetContent, SheetHeader, SheetTitle } from "@/components/ui/sheet";
import {
  askAiFindingAssist,
  askOrgChat,
  fetchAiAssistStatus,
  type OrgChatMessage,
} from "@/lib/api/ai-assist";
import { getApiErrorMessage } from "@/lib/api/errors";
import { runSecurityAudit } from "@/lib/api/vapt-web-health";
import type { SecurityAuditFinding, SecurityAuditReport } from "@/lib/api/types";
import { cn } from "@/lib/utils";

function statusBadge(status: string) {
  if (status === "fail") return <Badge variant="destructive">Fail</Badge>;
  if (status === "warning") return <Badge variant="warning">Warning</Badge>;
  return <Badge variant="secondary">Pass</Badge>;
}

function categoryLabel(category: string) {
  return category.replaceAll("_", " ");
}

export default function SecurityAuditPage() {
  const [targetUrl, setTargetUrl] = useState("");
  const [depth, setDepth] = useState<"standard" | "deep">("standard");
  const [authorized, setAuthorized] = useState(false);
  const [report, setReport] = useState<SecurityAuditReport | null>(null);
  const [filter, setFilter] = useState<"all" | "fail" | "warning" | "pass">("all");
  const [chatOpen, setChatOpen] = useState(false);
  const [activeFinding, setActiveFinding] = useState<SecurityAuditFinding | null>(null);
  const [chatMessages, setChatMessages] = useState<OrgChatMessage[]>([]);
  const [chatInput, setChatInput] = useState("");
  const chatEndRef = useRef<HTMLDivElement | null>(null);

  const aiStatusQuery = useQuery({
    queryKey: ["ai-assist-status"],
    queryFn: fetchAiAssistStatus,
    staleTime: 60_000,
  });

  const mutation = useMutation({
    mutationFn: runSecurityAudit,
    onSuccess: (data) => {
      setReport(data);
      toast.success("Security audit completed");
    },
    onError: (error) => toast.error(getApiErrorMessage(error)),
  });

  const aiMutation = useMutation({
    mutationFn: askAiFindingAssist,
    onSuccess: (data) => {
      setChatMessages((prev) => [...prev, { role: "assistant", content: data.suggestion }]);
    },
    onError: (error) => toast.error(getApiErrorMessage(error)),
  });

  const followUpMutation = useMutation({
    mutationFn: askOrgChat,
    onSuccess: (data) => {
      setChatMessages((prev) => [...prev, { role: "assistant", content: data.reply }]);
    },
    onError: (error) => toast.error(getApiErrorMessage(error)),
  });

  useEffect(() => {
    chatEndRef.current?.scrollIntoView({ behavior: "smooth" });
  }, [chatMessages, chatOpen, aiMutation.isPending, followUpMutation.isPending]);

  const findings = (report?.findings ?? []).filter((item) =>
    filter === "all" ? true : item.status === filter,
  );

  const chatBusy = aiMutation.isPending || followUpMutation.isPending;

  function findingPrompt(item: SecurityAuditFinding) {
    const target = report?.final_url || report?.target_url || targetUrl || "unknown target";
    return [
      `Help me fix this Website Security Audit finding on ${target}.`,
      `Title: ${item.title}`,
      `Status: ${item.status} · Severity: ${item.severity} · Category: ${item.category}`,
      `Explanation: ${item.explanation}`,
      item.suggestion ? `Built-in tip: ${item.suggestion}` : null,
    ]
      .filter(Boolean)
      .join("\n");
  }

  function openAiAssist(item: SecurityAuditFinding) {
    const userTurn: OrgChatMessage = { role: "user", content: findingPrompt(item) };
    setActiveFinding(item);
    setChatMessages([userTurn]);
    setChatInput("");
    setChatOpen(true);
    if (!aiStatusQuery.data?.configured) return;
    aiMutation.mutate({
      source: "security-audit",
      target: report?.final_url || report?.target_url || targetUrl,
      title: item.title,
      status: item.status,
      severity: item.severity,
      category: item.category,
      explanation: item.explanation,
      suggestion: item.suggestion,
      evidence: item.evidence ?? null,
    });
  }

  function closeChat(open: boolean) {
    setChatOpen(open);
    if (!open) {
      setActiveFinding(null);
      setChatMessages([]);
      setChatInput("");
    }
  }

  function sendFollowUp() {
    const text = chatInput.trim();
    if (!text || chatBusy) return;
    if (!aiStatusQuery.data?.configured) {
      toast.error("Add an xAI API key in Settings → API");
      return;
    }

    const history = chatMessages.slice(-8);
    setChatMessages((prev) => [...prev, { role: "user", content: text }]);
    setChatInput("");
    followUpMutation.mutate({ message: text, history });
  }

  return (
    <div className="mx-auto flex w-full max-w-6xl flex-col gap-6">
      <div>
        <Button variant="ghost" size="sm" className="-ml-2 mb-1 gap-1 px-2" asChild>
          <Link href="/vapt-web-health">
            <ArrowLeft className="h-4 w-4" />
            VAPT &amp; Web Health
          </Link>
        </Button>
        <h1 className="text-2xl font-semibold tracking-tight">Website Security Audit</h1>
        <p className="mt-1 text-sm text-muted-foreground">
          Phase-B checks for security misconfiguration, session/cookie hardening, CSRF form defenses,
          sensitive path exposure, and optional safe injection heuristics.
        </p>
      </div>

      <Card className="border-border/60">
        <CardHeader>
          <CardTitle className="flex items-center gap-2">
            <LockKeyhole className="h-5 w-5" />
            Run audit
          </CardTitle>
          <CardDescription>
            Standard maps configuration and surfaces. Deep adds safe reflected-XSS / SQL-error probes (no
            destructive payloads). Click <strong>Ask AI</strong> on a finding to open the assist chat.
            {aiStatusQuery.data && !aiStatusQuery.data.configured
              ? " Add an xAI key in Settings → API to enable AI Assist."
              : ""}
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-3">
          <form
            className="grid gap-3"
            onSubmit={(e) => {
              e.preventDefault();
              if (!authorized) {
                toast.error("Confirm you are authorized to security-test this domain");
                return;
              }
              if (targetUrl.trim() === "" || mutation.isPending) return;
              mutation.mutate({
                target_url: targetUrl.trim(),
                authorized: true,
                depth,
              });
            }}
          >
            <Input
              placeholder="https://example.com"
              value={targetUrl}
              onChange={(e) => setTargetUrl(e.target.value)}
            />
            <div className="flex flex-wrap gap-2">
              <Button
                type="button"
                size="sm"
                variant={depth === "standard" ? "default" : "outline"}
                onClick={() => setDepth("standard")}
              >
                Standard
              </Button>
              <Button
                type="button"
                size="sm"
                variant={depth === "deep" ? "default" : "outline"}
                onClick={() => setDepth("deep")}
              >
                Deep
              </Button>
            </div>
            <label className="flex items-start gap-2 text-sm">
              <input
                type="checkbox"
                className="mt-1"
                checked={authorized}
                onChange={(e) => setAuthorized(e.target.checked)}
              />
              <span>
                I own this site or am explicitly authorized to run security checks on it.
              </span>
            </label>
            <div>
              <Button type="submit" disabled={mutation.isPending || targetUrl.trim() === "" || !authorized}>
                {mutation.isPending ? "Auditing..." : "Run Security Audit"}
              </Button>
            </div>
          </form>
          <p className="text-xs text-muted-foreground">
            This is not a full manual pentest. It does not brute-force passwords, exploit RCE, or test
            complex business-logic authorization flaws.
          </p>
        </CardContent>
      </Card>

      {report ? (
        <>
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div className="flex flex-wrap gap-2">
              {(["all", "fail", "warning", "pass"] as const).map((value) => (
                <Button
                  key={value}
                  type="button"
                  size="sm"
                  variant={filter === value ? "default" : "outline"}
                  onClick={() => setFilter(value)}
                >
                  {value}
                </Button>
              ))}
            </div>
            <Button
              type="button"
              onClick={() => {
                void import("@/lib/api/reports")
                  .then(({ downloadReportPdf }) =>
                    downloadReportPdf("security-audit", report, {
                      meta: { target: report.final_url || report.target_url },
                      fileName: `security-audit-${report.host || "report"}.pdf`,
                    }),
                  )
                  .then(() => toast.success("PDF downloaded"))
                  .catch((error) => toast.error(getApiErrorMessage(error)));
              }}
            >
              <Download className="mr-2 h-4 w-4" />
              Download PDF
            </Button>
          </div>

          <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <Card className="border-border/60">
              <CardHeader className="pb-2">
                <CardDescription>Severity</CardDescription>
                <CardTitle className="text-2xl">{report.severity}</CardTitle>
              </CardHeader>
            </Card>
            <Card className="border-border/60">
              <CardHeader className="pb-2">
                <CardDescription>Risk score</CardDescription>
                <CardTitle className="text-2xl">{report.risk_score}</CardTitle>
              </CardHeader>
            </Card>
            <Card className="border-border/60">
              <CardHeader className="pb-2">
                <CardDescription>Failed</CardDescription>
                <CardTitle className="text-2xl">{report.summary.failed}</CardTitle>
              </CardHeader>
            </Card>
            <Card className="border-border/60">
              <CardHeader className="pb-2">
                <CardDescription>Warnings</CardDescription>
                <CardTitle className="text-2xl">{report.summary.warnings}</CardTitle>
              </CardHeader>
            </Card>
          </div>

          <Card className="border-border/60">
            <CardHeader>
              <CardTitle className="flex items-center gap-2 text-base">
                <ShieldAlert className="h-4 w-4" />
                Category coverage
              </CardTitle>
              <CardDescription>
                Mapped to common themes: misconfiguration, auth/session, CSRF, exposure, injection,
                XSS surface.
              </CardDescription>
            </CardHeader>
            <CardContent className="overflow-x-auto">
              <table className="w-full text-sm">
                <thead className="text-left text-xs text-muted-foreground">
                  <tr>
                    <th className="py-2 pr-3">Category</th>
                    <th className="py-2 pr-3">Pass</th>
                    <th className="py-2 pr-3">Warning</th>
                    <th className="py-2">Fail</th>
                  </tr>
                </thead>
                <tbody>
                  {Object.entries(report.categories).map(([name, counts]) => (
                    <tr key={name} className="border-t border-border/60">
                      <td className="py-2 pr-3 capitalize">{categoryLabel(name)}</td>
                      <td className="py-2 pr-3">{counts.pass}</td>
                      <td className="py-2 pr-3">{counts.warning}</td>
                      <td className="py-2">{counts.fail}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </CardContent>
          </Card>

          <Card className="border-border/60">
            <CardHeader>
              <CardTitle className="text-base">Findings</CardTitle>
              <CardDescription>
                {findings.length} shown · target {report.final_url || report.target_url}
              </CardDescription>
            </CardHeader>
            <CardContent className="space-y-3">
              {findings.length === 0 ? (
                <p className="text-sm text-muted-foreground">No findings for this filter.</p>
              ) : (
                findings.map((item: SecurityAuditFinding, idx) => (
                  <div key={`${item.title}-${idx}`} className="rounded-lg border border-border/60 p-3">
                    <div className="flex flex-wrap items-center gap-2">
                      {statusBadge(item.status)}
                      <Badge variant="outline">{item.severity}</Badge>
                      <span className="text-xs capitalize text-muted-foreground">
                        {categoryLabel(item.category)}
                      </span>
                      <Button
                        type="button"
                        size="sm"
                        variant="secondary"
                        className="ml-auto gap-1.5"
                        onClick={() => openAiAssist(item)}
                      >
                        <MessageCircle className="h-3.5 w-3.5" />
                        Ask AI
                      </Button>
                    </div>
                    <p className="mt-2 font-medium">{item.title}</p>
                    <p className="mt-1 text-sm text-muted-foreground">{item.explanation}</p>
                    <p className="mt-2 text-sm">
                      <span className="font-medium">Suggestion:</span> {item.suggestion}
                    </p>
                  </div>
                ))
              )}
            </CardContent>
          </Card>

          {report.scope_note ? (
            <p className="text-xs text-muted-foreground">{report.scope_note}</p>
          ) : null}
        </>
      ) : null}

      <Sheet open={chatOpen} onOpenChange={closeChat}>
        <SheetContent
          side="right"
          className="flex h-full w-full max-w-full flex-col border-l p-0 sm:max-w-md md:max-w-lg"
        >
          <SheetHeader className="border-b border-border/60 px-4 pb-3 pt-4 pr-12 text-left">
            <SheetTitle className="flex items-center gap-2 text-base">
              <Sparkles className="h-4 w-4" />
              AI Assist
            </SheetTitle>
            <p className="text-xs text-muted-foreground">
              Chat about this finding · ask follow-ups · powered by xAI
            </p>
          </SheetHeader>

          <div className="flex min-h-0 flex-1 flex-col gap-3 overflow-y-auto px-4 py-4">
            {chatMessages.map((msg, idx) => (
              <div
                key={`${msg.role}-${idx}`}
                className={cn(
                  "max-w-[92%] rounded-2xl px-3.5 py-2.5 text-sm leading-relaxed",
                  msg.role === "user"
                    ? "ml-auto rounded-br-md bg-primary text-primary-foreground"
                    : "mr-auto rounded-bl-md border border-border/60 bg-muted/30",
                )}
              >
                <p
                  className={cn(
                    "text-[11px] font-medium uppercase tracking-wide",
                    msg.role === "user" ? "opacity-80" : "text-muted-foreground",
                  )}
                >
                  {msg.role === "user" ? "You" : "AI Assist"}
                </p>
                <div className="mt-1 whitespace-pre-wrap">
                  {msg.role === "user" && activeFinding && idx === 0 ? (
                    <>
                      <p className="font-medium">{activeFinding.title}</p>
                      <p className="mt-1 text-xs opacity-90">{activeFinding.explanation}</p>
                      {activeFinding.suggestion ? (
                        <p className="mt-2 text-xs opacity-80">Built-in tip: {activeFinding.suggestion}</p>
                      ) : null}
                    </>
                  ) : (
                    msg.content
                  )}
                </div>
              </div>
            ))}

            {chatBusy ? (
              <div className="mr-auto flex max-w-[92%] items-center gap-2 rounded-2xl rounded-bl-md border border-border/60 bg-muted/40 px-3.5 py-2.5 text-sm text-muted-foreground">
                <Loader2 className="h-3.5 w-3.5 animate-spin" />
                Thinking…
              </div>
            ) : null}

            {!aiStatusQuery.data?.configured ? (
              <div className="mr-auto max-w-[92%] rounded-2xl rounded-bl-md border border-border/60 bg-muted/40 px-3.5 py-2.5 text-sm text-muted-foreground">
                Configure xAI in Settings → API to enable chat.
              </div>
            ) : null}

            <div ref={chatEndRef} />
          </div>

          <div className="border-t border-border/60 p-4">
            <form
              className="flex items-end gap-2"
              onSubmit={(e) => {
                e.preventDefault();
                sendFollowUp();
              }}
            >
              <textarea
                value={chatInput}
                onChange={(e) => setChatInput(e.target.value)}
                rows={2}
                placeholder="Ask a follow-up… e.g. how do I fix this in nginx?"
                className="min-h-[44px] flex-1 resize-none rounded-xl border border-input bg-background px-3 py-2 text-sm outline-none ring-offset-background placeholder:text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring"
                onKeyDown={(e) => {
                  if (e.key === "Enter" && !e.shiftKey) {
                    e.preventDefault();
                    sendFollowUp();
                  }
                }}
              />
              <Button
                type="submit"
                size="icon"
                className="h-10 w-10 shrink-0 rounded-xl"
                disabled={chatBusy || !chatInput.trim() || !aiStatusQuery.data?.configured}
              >
                {chatBusy ? <Loader2 className="h-4 w-4 animate-spin" /> : <SendHorizontal className="h-4 w-4" />}
              </Button>
            </form>
            <div className="mt-3 flex flex-wrap gap-2">
              <Button
                type="button"
                variant="secondary"
                className="flex-1 gap-1.5"
                disabled={!activeFinding || chatBusy || !aiStatusQuery.data?.configured}
                onClick={() => activeFinding && openAiAssist(activeFinding)}
              >
                <Sparkles className="h-4 w-4" />
                Regenerate
              </Button>
              <Button type="button" variant="outline" onClick={() => closeChat(false)}>
                Close
              </Button>
            </div>
          </div>
        </SheetContent>
      </Sheet>
    </div>
  );
}
