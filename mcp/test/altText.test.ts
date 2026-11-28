import { describe, expect, it } from 'vitest';
import { shapePost } from '../src/tools/shape.js';
import type { V1Post } from '../src/tools/shape.js';

const base = { id: '01JPOSTPOSTPOSTPOSTPOSTPO1', caption: 'Hi', type: 'post', labels: [], scheduled_at: null, status: 'draft', fail_reason: null, approval: null, created_at: '2026-11-28T00:00:00Z', targets: [] } as unknown as V1Post;

describe('alt text in get_post / shapePost', () => {
  it('returns alt_texts keyed by media url, only for images that have one', () => {
    const out = shapePost({ ...base, media: [{ url: 'https://cdn.test/a.jpg', alt: 'Coffee' }, { url: 'https://cdn.test/b.jpg' }] } as V1Post);
    expect(out.media).toEqual(['https://cdn.test/a.jpg', 'https://cdn.test/b.jpg']);
    expect(out.alt_texts).toEqual({ 'https://cdn.test/a.jpg': 'Coffee' });
  });

  it('leaves alt_texts out when no image has alt text', () => {
    const out = shapePost({ ...base, media: [{ url: 'https://cdn.test/a.jpg' }] } as V1Post);
    expect(out).not.toHaveProperty('alt_texts');
  });
});
