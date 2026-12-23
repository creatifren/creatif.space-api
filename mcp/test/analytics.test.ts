import { describe, expect, it, vi } from 'vitest';
import { PostHogAnalytics } from '../src/analytics.js';

/** A fetch that records each PostHog capture body. */
function recorder() {
  const bodies: Record<string, unknown>[] = [];
  const fetchImpl = async (_url: string, init?: RequestInit) => {
    bodies.push(JSON.parse(String(init?.body)));
    return new Response('{}', { status: 200 });
  };
  return { bodies, fetchImpl };
}

describe('PostHogAnalytics', () => {
  it('free_tool_called: tool and network only, no person profile, no geo-IP', async () => {
    const { bodies, fetchImpl } = recorder();
    new PostHogAnalytics('phc_test', 'https://us.i.posthog.com', fetchImpl as never).freeToolCalled({ tool: 'connect_guide', network: 'instagram' });
    await new Promise((r) => setTimeout(r, 0));

    expect(bodies).toHaveLength(1);
    expect(bodies[0]).toMatchObject({ event: 'free_tool_called', distinct_id: 'mcp-free-tools' });
    expect(bodies[0]!.properties).toEqual({
      tool: 'connect_guide',
      network: 'instagram',
      $lib: 'creatif-mcp',
      $process_person_profile: false,
      $geoip_disable: true,
    });
  });

  const event = { tool: 'list_channels', client_surface: 'claude', client_name: 'Claude', ok: true, code: 'ok', duration_ms: 5, ms: 5 } as const;

  it('tries once more when the connection fails, with the same event id', async () => {
    const bodies: Record<string, unknown>[] = [];
    const flaky = async (_url: string, init?: RequestInit) => {
      bodies.push(JSON.parse(String(init?.body)));
      if (bodies.length === 1) throw new TypeError('fetch failed', { cause: { code: 'ETIMEDOUT' } });
      return new Response('{}', { status: 200 });
    };
    new PostHogAnalytics('phc_test', 'https://us.i.posthog.com', flaky as never, 0).toolCalled('01USER', event);
    await vi.waitFor(() => expect(bodies).toHaveLength(2));
    expect(bodies[0]!.uuid).toMatch(/^[0-9a-f-]{36}$/);
    expect(bodies[1]).toEqual(bodies[0]);
  });

  it('gives up after two tries with one log line, and does not repeat a refused event', async () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
    let calls = 0;
    const down = async () => (calls++, new Response('', { status: 503 }));
    new PostHogAnalytics('phc_test', 'https://us.i.posthog.com', down as never, 0).toolCalled('01USER', event);
    await vi.waitFor(() => expect(warn).toHaveBeenCalledTimes(1));
    expect(calls).toBe(2);
    expect(warn.mock.calls[0]![0]).toBe('analytics: mcp_tool_called not delivered (HTTP 503)');

    calls = 0;
    const refused = async () => (calls++, new Response('', { status: 400 }));
    new PostHogAnalytics('phc_test', 'https://us.i.posthog.com', refused as never, 0).toolCalled('01USER', event);
    await vi.waitFor(() => expect(warn).toHaveBeenCalledTimes(2));
    expect(calls).toBe(1);
    warn.mockRestore();
  });
});
