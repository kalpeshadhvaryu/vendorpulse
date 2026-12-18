"use client";

import { useState } from "react";
import { Check, Copy, Eye, EyeOff, RefreshCw } from "lucide-react";
import { toast } from "sonner";

import { Button } from "@/components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { generateTemporaryPassword } from "@/lib/admin/helpers";
import { appPath } from "@/lib/app-path";

export async function copyText(value: string, label = "Copied") {
  try {
    await navigator.clipboard.writeText(value);
    toast.success(label);
    return true;
  } catch {
    toast.error("Could not copy to clipboard");
    return false;
  }
}

export function AdminPasswordField({
  label = "Password",
  value,
  onChange,
  disabled = false,
  placeholder,
}: {
  label?: string;
  value: string;
  onChange: (next: string) => void;
  disabled?: boolean;
  placeholder?: string;
}) {
  // Visible by default so Global Admins can view and copy credentials easily.
  const [visible, setVisible] = useState(true);
  const [copied, setCopied] = useState(false);

  const handleCopy = async () => {
    if (!value) return;
    const ok = await copyText(value, "Password copied");
    if (ok) {
      setCopied(true);
      window.setTimeout(() => setCopied(false), 1800);
    }
  };

  return (
    <div className="grid gap-2">
      <Label>{label}</Label>
      <div className="flex gap-2">
        <div className="relative flex-1">
          <Input
            type={visible ? "text" : "password"}
            value={value}
            onChange={(e) => onChange(e.target.value)}
            disabled={disabled}
            placeholder={placeholder}
            className="pr-10 font-mono"
            autoComplete="new-password"
          />
          <button
            type="button"
            disabled={disabled}
            onClick={() => setVisible((v) => !v)}
            className="absolute right-2.5 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground disabled:opacity-40"
            title={visible ? "Hide password" : "Show password"}
            aria-label={visible ? "Hide password" : "Show password"}
          >
            {visible ? <EyeOff className="h-4 w-4" /> : <Eye className="h-4 w-4" />}
          </button>
        </div>
        <Button
          type="button"
          variant="outline"
          size="icon"
          disabled={disabled || !value}
          onClick={() => void handleCopy()}
          title="Copy password"
          aria-label="Copy password"
        >
          {copied ? <Check className="h-4 w-4 text-emerald-600" /> : <Copy className="h-4 w-4" />}
        </Button>
        <Button
          type="button"
          variant="outline"
          disabled={disabled}
          onClick={() => {
            onChange(generateTemporaryPassword());
            setVisible(true);
          }}
          className="gap-1.5"
        >
          <RefreshCw className="h-3.5 w-3.5" />
          Generate
        </Button>
      </div>
    </div>
  );
}

export type RevealedCredentials = {
  title: string;
  description?: string;
  name?: string;
  email: string;
  password: string;
  userId?: string;
};

export function UserCredentialsDialog({
  credentials,
  onClose,
  onOpenUser,
}: {
  credentials: RevealedCredentials | null;
  onClose: () => void;
  onOpenUser?: (userId: string) => void;
}) {
  const loginUrl =
    typeof window !== "undefined"
      ? `${window.location.origin}${appPath("/login")}`
      : "https://vendorpulse.veravalonline.com/web_dashboard/login";

  const fullText = credentials
    ? [
        credentials.name ? `Name: ${credentials.name}` : null,
        `Email: ${credentials.email}`,
        `Password: ${credentials.password}`,
        `Sign in: ${loginUrl}`,
      ]
        .filter(Boolean)
        .join("\n")
    : "";

  return (
    <Dialog open={Boolean(credentials)} onOpenChange={(open) => (!open ? onClose() : undefined)}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{credentials?.title ?? "User credentials"}</DialogTitle>
          <DialogDescription>
            {credentials?.description ??
              "An email with these credentials was sent. You can also copy and share them manually."}
          </DialogDescription>
        </DialogHeader>
        {credentials ? (
          <div className="space-y-3 py-2 text-sm">
            <div className="rounded-lg border border-border/70 bg-muted/30 p-3 space-y-2">
              {credentials.name ? (
                <div>
                  <p className="text-xs text-muted-foreground">Name</p>
                  <p className="font-medium">{credentials.name}</p>
                </div>
              ) : null}
              <div>
                <p className="text-xs text-muted-foreground">Email</p>
                <p className="font-mono text-xs sm:text-sm">{credentials.email}</p>
              </div>
              <div>
                <p className="text-xs text-muted-foreground">Password</p>
                <p className="select-all rounded bg-background px-2 py-1.5 font-mono text-sm font-semibold tracking-wide">
                  {credentials.password}
                </p>
              </div>
              <div>
                <p className="text-xs text-muted-foreground">Sign-in URL</p>
                <p className="break-all font-mono text-xs text-muted-foreground">{loginUrl}</p>
              </div>
            </div>
            <div className="flex flex-wrap gap-2">
              <Button
                type="button"
                variant="outline"
                size="sm"
                className="gap-1.5"
                onClick={() => void copyText(credentials.password, "Password copied")}
              >
                <Copy className="h-3.5 w-3.5" />
                Copy password
              </Button>
              <Button
                type="button"
                size="sm"
                className="gap-1.5"
                onClick={() => void copyText(fullText, "Full credentials copied")}
              >
                <Copy className="h-3.5 w-3.5" />
                Copy full details
              </Button>
            </div>
          </div>
        ) : null}
        <DialogFooter>
          {credentials?.userId && onOpenUser ? (
            <Button
              type="button"
              variant="outline"
              onClick={() => onOpenUser(credentials.userId!)}
            >
              Open user profile
            </Button>
          ) : null}
          <Button type="button" onClick={onClose}>
            Done
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
