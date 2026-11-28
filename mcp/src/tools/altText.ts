import { z } from 'zod';

/** Alt text per image (28 Nov 2026): stored on each media item of the post. */
export const altTextsInput = z.record(z.string().min(1).max(2000), z.string().trim().max(1000)).optional();

/** What the networks do with it, as the publishing service applies it today. */
export const ALT_RULE =
  'alt_texts describes each image for screen readers (up to 1,000 characters). Bluesky gets it per image; Instagram and Pinterest get the first image’s (Pinterest up to 500); X, LinkedIn, Threads and Facebook do not receive it yet — it stays on the post and its approval link.';
