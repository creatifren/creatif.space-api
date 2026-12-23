import { randomUUID } from 'node:crypto';
import type { FetchLike } from './auth/introspection.js';

/** Which kind of client made the call, from the OAuth client name (or an API key). */
export type ClientSurface = 'claude' | 'chatgpt' | 'cursor' | 'vscode' | 'api_key' | 'other';

export function clientSurface(clientName: string, tokenType: string): ClientSurface {
  if (tokenType === 'api_key') return 'api_key';
  const n = clientName.toLowerCase();
  if (n.includes('claude') || n.includes('anthropic')) return 'claude';
  if (n.includes('chatgpt') || n.includes('openai')) return 'chatgpt';
  if (n.includes('cursor')) return 'cursor';
  if (n.includes('vs code') || n.includes('vscode') || n.includes('visual studio code') || n.includes('copilot')) return 'vscode';
  return 'other';
}

/**
 * mcp_tool_called: metadata only — never arguments, captions, ids or any
 * text the user wrote. `ms` and `error` are the earlier names of
 * duration_ms and code, kept so existing dashboards keep working.
 */
export interface ToolCallEvent {
  tool: string;
  client_surface: ClientSurface;
  client_name: string;
  ok: boolean;
  /** "ok", or the error code the tool answered (scope_missing, rate_limited, …). */
  code: string;
  duration_ms: number;
  ms: number;
  /** Error code when ok is false. Never content. */
  error?: string;
}

export interface Analytics {
  toolCalled(distinctId: string, event: ToolCallEvent): void;
}

/** free_tool_called: which tool, which network. No caption text, no user data. */
export interface FreeToolEvent {
  tool: string;
  network: string | null;
}

export interface FreeAnalytics {
  freeToolCalled(event: FreeToolEvent): void;
}

/** /free has no user: every event shares this id and makes no person profile. */
export const FREE_DISTINCT_ID = 'mcp-free-tools';

export const noopAnalytics: Analytics & FreeAnalytics = { toolCalled: () => {}, freeToolCalled: () => {} };

/** PostHog capture, fire-and-forget. Properties are metadata only — no captions, ids or payloads. */
export class PostHogAnalytics implements Analytics, FreeAnalytics {
  constructor(
    private readonly key: string,
    private readonly host: string,
    private readonly fetchImpl: FetchLike = fetch,
    private readonly retryMs = 1_000,
  ) {}

  toolCalled(distinctId: string, event: ToolCallEvent): void {
    this.capture('mcp_tool_called', distinctId, { ...event, $lib: 'creatif-mcp' });
  }

  freeToolCalled(event: FreeToolEvent): void {
    this.capture('free_tool_called', FREE_DISTINCT_ID, {
      tool: event.tool,
      network: event.network,
      $lib: 'creatif-mcp',
      $process_person_profile: false,
      // No location from the caller's IP (CTO q1550): /free has no user.
      $geoip_disable: true,
    });
  }

  private capture(name: string, distinctId: string, properties: Record<string, unknown>): void {
    const body = JSON.stringify({
      api_key: this.key,
      event: name,
      distinct_id: distinctId,
      properties,
      timestamp: new Date().toISOString(),
      // The same id on the second try: PostHog keeps one of the two.
      uuid: randomUUID(),
    });
    void this.deliver(name, body);
  }

  /** Two tries, then one log line: a lost event used to leave no trace at all. */
  private async deliver(name: string, body: string): Promise<void> {
    let why = '';
    for (let attempt = 1; attempt <= 2; attempt++) {
      try {
        const res = await this.fetchImpl(`${this.host}/i/v0/e/`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body,
          signal: AbortSignal.timeout(10_000),
        });
        if (res.ok) return;
        why = `HTTP ${res.status}`;
        // Refused for what it is: sending it again changes nothing.
        if (res.status < 500 && res.status !== 429) break;
      } catch (e) {
        const cause = (e as { cause?: { code?: unknown } } | null)?.cause?.code;
        why = typeof cause === 'string' ? cause : e instanceof Error ? e.name : 'failed';
      }
      if (attempt === 1) await new Promise((r) => setTimeout(r, this.retryMs));
    }
    // The event's name and the reason only, never its content.
    console.warn(`analytics: ${name} not delivered (${why})`);
  }
}

export function analyticsFrom(key: string | null, host: string): Analytics & FreeAnalytics {
  return key ? new PostHogAnalytics(key, host) : noopAnalytics;
}
