import { z } from 'zod';
import { ToolError } from '../errors.js';
import { defineTool, describeTool } from './define.js';
import { pageInput, pageOf } from './paging.js';

/*
 * Prototype v1.32 (live API #335, 20 Dec 2026): Share plan links (one fixed
 * link per client label or per channel), Saved captions, and a post's
 * version history (what the client was shown each time).
 */

const READ_ONLY = { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false } as const;

const ulid = (what: string) => z.string().trim().min(10).max(26).describe(`${what} id, as returned by the list tools`);

interface V1SharePlan {
  id: string;
  kind: 'label' | 'account';
  slug: string | null;
  url: string | null;
  title: string | null;
  ask_for_approval: boolean;
  answer_hours: number;
  approver_email: string | null;
  label_id: string | null;
  account_ids: string[];
  counts: Record<string, number>;
  opened_at: string | null;
}

interface V1SavedCaption {
  id: string;
  name: string;
  text: string;
  label_id: string | null;
}

interface V1Version {
  version: number;
  kind: 'sent' | 'resent' | 'edited_kept';
  label: string;
  caption: string | null;
  captions_by_channel: Record<string, string>;
  by: string | null;
  created_at: string | null;
}

export const getSharePlanLink = defineTool({
  name: 'get_share_plan_link',
  title: 'Get a Share plan link',
  description: describeTool({
    does: 'Gives the one fixed Share plan link of a client (all its channels) or of one channel: creatif.space/{username}/{slug}. The client sees every scheduled post there (never drafts) and approves when "Ask for approval" is on.',
    when: 'when the user wants to share their plan with a client or asks for "the client link". Pass client_id (from list_clients) or channel_id (from list_channels), not both. The same link is returned every time; it is made on first use.',
    example: 'get_share_plan_link { "client_id": "01JK…" } → { url: "https://creatif.space/rizal/kopi-senja", ask_for_approval: true, answer_hours: 24, approver_email, counts }',
    rules: 'Only the approver (the client’s approver email) can open it, after signing in; give the user the url to send. A post not approved answer_hours before its time does not go out. The address, the switch and answer_hours are changed in creatif.space → Share plan.',
    errors: [
      ['invalid_input', 'pass exactly one of client_id or channel_id'],
      ['not_found', 'take the id from list_clients or list_channels'],
      ['upstream_unavailable', 'wait a minute and call again'],
    ],
  }),
  scope: 'read',
  input: {
    client_id: ulid('Client').optional().describe('Share plan for this client and all its channels (id from list_clients)'),
    channel_id: ulid('Channel').optional().describe('Share plan for this one channel (id from list_channels)'),
  },
  annotations: READ_ONLY,
  notFound: { what: 'That client or channel', next: 'Take a client id from list_clients or a channel id from list_channels and call again.' },
  run: async (args, { v1 }) => {
    if (Boolean(args.client_id) === Boolean(args.channel_id)) {
      throw new ToolError('invalid_input', 'Pass exactly one of client_id or channel_id.', 'Call again with a client_id from list_clients, or a channel_id from list_channels.');
    }
    const { data } = args.client_id
      ? await v1.get<{ data: V1SharePlan }>(`/client-labels/${encodeURIComponent(args.client_id)}/share`)
      : await v1.get<{ data: V1SharePlan }>(`/social-accounts/${encodeURIComponent(args.channel_id as string)}/share`);
    return {
      id: data.id,
      for: data.kind === 'label' ? 'client' : 'channel',
      title: data.title,
      url: data.url,
      ask_for_approval: data.ask_for_approval,
      answer_hours: data.answer_hours,
      approver_email: data.approver_email,
      client_id: data.label_id,
      channel_ids: data.account_ids,
      counts: data.counts,
      opened: data.opened_at !== null,
      note: data.url
        ? data.approver_email
          ? 'Send the url to the approver; they sign in with that email to see the plan.'
          : 'This client has no approver email yet: only the user can open the link until one is set (update_client).'
        : 'The account has no creatif.space username yet, so the link has no address until the user claims one in creatif.space → Profile.',
    };
  },
});

export const listSavedCaptions = defineTool({
  name: 'list_saved_captions',
  title: 'List saved captions',
  description: describeTool({
    does: 'Lists the user’s Saved captions: reusable caption text with a name, for every client or one client.',
    when: 'before draft_post or update_post when the user asks for "our usual caption", an opening line or a call to action they saved.',
    example: 'list_saved_captions { "client_id": "01JK…" } → { count, total, next_cursor: null, captions: [{ id, name: "CTA", text: "Link in bio", client_id: null }] }',
    rules: 'Read-only. client_id narrows to that client’s captions plus the ones for every client. Saved captions are edited in creatif.space → Post settings → Saved captions.',
    errors: [['upstream_unavailable', 'wait a minute and call again']],
  }),
  scope: 'read',
  input: {
    client_id: ulid('Client').optional().describe('Only this client’s captions and the ones for every client (id from list_clients)'),
    ...pageInput(100, 50, 'saved captions'),
  },
  annotations: READ_ONLY,
  run: async (args, { v1 }) => {
    const { data } = await v1.get<{ data: { saved_captions?: V1SavedCaption[] } }>('/me/social-settings');
    const all = (data.saved_captions ?? []).filter((c) => !args.client_id || c.label_id === null || c.label_id === args.client_id);
    const { page, next_cursor, total } = pageOf('list_saved_captions', { client_id: args.client_id }, all, args.limit, args.cursor);
    return { count: page.length, total, captions: page.map((c) => ({ id: c.id, name: c.name, text: c.text, client_id: c.label_id })), next_cursor };
  },
});

export const getPostVersions = defineTool({
  name: 'get_post_versions',
  title: 'Get a post’s version history',
  description: describeTool({
    does: 'Shows a post’s version history: each version the client was shown (sent for approval, sent again after changes) and each edit kept approved, newest first.',
    when: 'when the user or their client asks what changed in a post, or before answering "did the client see this caption?".',
    example: 'get_post_versions { "post_id": "01JP…" } → { count, versions: [{ version: 2, kind: "resent", label: "Sent again", caption, by, created_at }] }',
    rules: 'Read-only. A post never sent for approval has no versions. captions_by_channel holds a channel’s own caption where it differs.',
    errors: [
      ['not_found', 'take the post id from list_posts'],
      ['upstream_unavailable', 'wait a minute and call again'],
    ],
  }),
  scope: 'read',
  input: { post_id: ulid('Post') },
  annotations: READ_ONLY,
  notFound: { what: 'That post', next: 'Take the post id from list_posts and call again.' },
  run: async (args, { v1 }) => {
    const { data } = await v1.get<{ data: V1Version[] }>(`/social-posts/${encodeURIComponent(args.post_id)}/versions`);
    return {
      count: data.length,
      versions: data.map((v) => ({
        version: v.version,
        kind: v.kind,
        label: v.label,
        caption: v.caption,
        captions_by_channel: v.captions_by_channel,
        by: v.by,
        created_at: v.created_at,
      })),
    };
  },
});

export const v132Tools = [getSharePlanLink, listSavedCaptions, getPostVersions];
