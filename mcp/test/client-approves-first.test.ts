import { afterEach, describe, expect, it } from 'vitest';
import { post } from './fixtures.js';
import { previewTokens } from '../src/tools/m2.js';
import { retryTokens } from '../src/tools/retry.js';
import { batchPreviews } from '../src/tools/scheduleBatch.js';
import { payload, startApp, TOKEN_FULL } from './helpers.js';

/* Rizal, 24 Dec 2026: a post whose client approves first waits for them, and Claude says so:
   that it is held, who it waits for, and what comes next. The API decides; these pin the words. */

const P1 = '01JPOSTPOSTPOSTPOSTPOSTPO1';
const P2 = '01JPOSTPOSTPOSTPOSTPOSTPO2';
const IG = '01JACCTACCTACCTACCTACCTIG1';
const AT = new Date(Date.now() + 5 * 86_400_000).toISOString();
const DINA = { client_id: '01JCLIENTCLIENTCLIENTCLIE1', client: 'Kopi Senja', approver: 'Dina' };
const WAITS = { ...DINA, share_url: 'https://creatif.space/rani/kopi-senja' };

let app: Awaited<ReturnType<typeof startApp>> | undefined;
afterEach(async () => {
  await app?.close();
  app = undefined;
  previewTokens.clear();
  retryTokens.clear();
  batchPreviews.clear();
});

const shown = (id: string, client: object | null, canAfford = true) => ({
  body: {
    data: {
      post_id: id, sendable: true, status: 'draft', scheduled_at: null,
      targets: [{ channel_id: IG, platform: 'instagram', username: 'studio', usable: true, credits: 15 }],
      credits: { price: 15, from_topup: 0, monthly_balance: canAfford ? 300 : 0, topup_balance: 0, can_afford: canAfford },
      client_approval: client,
      confirm_token: `tok-${id}`,
      confirm_expires_at: new Date(Date.now() + 600_000).toISOString(),
    },
  },
});
const held = (id: string) => post(id, { status: 'scheduled', approval: 'client', scheduled_at: AT });
const open = async (routes: Record<string, unknown>) => {
  app = await startApp({ routes: routes as never });
  return app.connect(TOKEN_FULL);
};
const sends = () => app!.v1.calls.filter((c) => c.method === 'POST');

describe('a client who approves first', () => {
  it('schedule_post: the preview and the answer both say it waits, for whom, and what is next', async () => {
    const client = await open({
      [`GET /social-posts/${P1}/send-preview`]: () => shown(P1, DINA, false),
      [`POST /social-posts/${P1}/send`]: () => ({ body: { data: held(P1), client_approval: WAITS } }),
    });
    const args = { post_id: P1, scheduled_at: AT };
    const first = payload(await client.callTool({ name: 'schedule_post', arguments: args }));
    expect(first.waits_for).toEqual(DINA);
    expect(first.next).toContain('Dina for approval first');
    // Paid when it goes out: a short balance does not stop it now.
    expect(first.blocked).toBeUndefined();

    const out = payload(await client.callTool({ name: 'schedule_post', arguments: { ...args, confirm: true } }));
    expect(out.post.status).toBe('waiting_for_approval');
    expect(out.waits_for).toEqual(WAITS);
    expect(out.note).toMatch(/^Not published: it waits for Dina \(client Kopi Senja\)/);
    expect(out.note).toContain(WAITS.share_url);
    expect(out.note).not.toContain('It will publish');
  });

  it('publish_post: says who approves and asks for a time; nothing is sent', async () => {
    const client = await open({ [`GET /social-posts/${P1}/send-preview`]: () => shown(P1, DINA) });
    const out = payload(await client.callTool({ name: 'publish_post', arguments: { post_id: P1 } }));
    expect(out.blocked[0]).toContain('Dina (client Kopi Senja) approves this post first');
    expect(out.next).toContain('schedule_post');
    expect(sends()).toEqual([]);
  });

  it('publish_post confirmed anyway: the API refuses, and the next step is a time, not a way around', async () => {
    const client = await open({
      [`GET /social-posts/${P1}/send-preview`]: () => shown(P1, DINA),
      [`POST /social-posts/${P1}/send`]: () => ({
        status: 409,
        body: { code: 'client_approval_required', message: 'Nothing was published: Dina approves this post first.', next_step: 'Pick a time and schedule it.', client_approval: DINA },
      }),
    });
    await client.callTool({ name: 'publish_post', arguments: { post_id: P1 } });
    const res = await client.callTool({ name: 'publish_post', arguments: { post_id: P1, confirm: true } });
    expect(res.isError).toBe(true);
    const text = JSON.stringify(res);
    expect(text).toContain('approval_required');
    expect(text).toContain('Pick a time and schedule it.');
    expect(text).toContain('do not change the client or its approver');
  });

  it('schedule_posts: names the waiting ones, and their Credits are not in the total', async () => {
    const posts = [{ post_id: P1, scheduled_at: AT }, { post_id: P2, scheduled_at: AT }];
    const client = await open({
      [`GET /social-posts/${P1}/send-preview`]: () => shown(P1, DINA),
      [`GET /social-posts/${P2}/send-preview`]: () => shown(P2, null),
      'POST /social-posts/send-batch': () => ({ body: { data: { scheduled: [post(P2, { status: 'scheduled' }), held(P1)], client_approval: { [P1]: WAITS } } } }),
    });
    const first = payload(await client.callTool({ name: 'schedule_posts', arguments: { posts } }));
    expect(first).toMatchObject({ total_credit_cost: 15, waiting_for_client: 1 });
    expect(first.posts[0].waits_for).toEqual(DINA);
    expect(first.posts[1].waits_for).toBeUndefined();

    const out = payload(await client.callTool({ name: 'schedule_posts', arguments: { posts, confirm: true } }));
    expect(out.scheduled.find((p: { id: string }) => p.id === P1).waits_for).toEqual(WAITS);
    expect(out.next_step).toMatch(/^1 is scheduled\. The posts with waits_for are held for their client\./);
    expect(out.next_step).not.toContain('All 2 are scheduled');
  });

  it('schedule_posts: the hold failing, or a post changed meanwhile, is said as it is', async () => {
    const posts = [{ post_id: P1, scheduled_at: AT }, { post_id: P2, scheduled_at: AT }];
    const previews = { [`GET /social-posts/${P1}/send-preview`]: () => shown(P1, DINA), [`GET /social-posts/${P2}/send-preview`]: () => shown(P2, null) };
    let client = await open({
      ...previews,
      'POST /social-posts/send-batch': () => ({ status: 409, body: { code: 'hold_failed', message: 'The posts for your client are still drafts: schedule them again. The other 1 are scheduled.', scheduled: [P2] } }),
    });
    await client.callTool({ name: 'schedule_posts', arguments: { posts } });
    const failed = JSON.stringify(await client.callTool({ name: 'schedule_posts', arguments: { posts, confirm: true } }));
    expect(failed).toContain('batch_failed');
    expect(failed).toContain('details.scheduled');
    expect(failed).not.toMatch(/nothing was (done|scheduled)/i);
    await app!.close();
    batchPreviews.clear();

    client = await open({ ...previews, 'POST /social-posts/send-batch': () => ({ body: { data: { scheduled: [post(P2, { status: 'scheduled' })], skipped: [P1] } } }) });
    await client.callTool({ name: 'schedule_posts', arguments: { posts } });
    const out = payload(await client.callTool({ name: 'schedule_posts', arguments: { posts, confirm: true } }));
    expect(out.not_scheduled).toEqual([P1]);
    expect(out.next_step).toMatch(/^1 scheduled\. 1 not scheduled/);
  });

  it('retry_post: not sent again; a new draft goes to the client', async () => {
    const client = await open({
      [`GET /social-posts/${P1}/retry-preview`]: () => ({
        body: { data: { post_id: P1, status: 'failed', retryable: false, blocked: { code: 'client_approval_required', message: 'Nothing was sent: Dina approves posts on these channels first.', client_approval: DINA }, targets: [], credits: { price: 0, from_topup: 0, monthly_balance: 0, topup_balance: 0 } } },
      }),
    });
    const out = payload(await client.callTool({ name: 'retry_post', arguments: { post_id: P1, confirm: true } }));
    expect(out).toMatchObject({ confirmation_required: false, blocked_code: 'client_approval_required', waits_for: DINA });
    expect(out.next).toContain('schedule_post');
    expect(sends()).toEqual([]);
  });
});
