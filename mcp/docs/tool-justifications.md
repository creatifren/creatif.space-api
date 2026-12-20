# Tool justifications

One line per tool, for directory review forms (Claude Connectors Directory,
ChatGPT Apps). Hints are the tool's MCP annotations; `test/annotations.test.ts`
fails if this file misses a tool or a tool lacks its title or any hint.

Rules: `openWorldHint` is true for tools that reach outside the workspace:
post publicly to a social network or the public web, email or notify another
person, or make a link anyone can open. `destructiveHint` is true for tools
that post publicly, delete, replace, revoke or record an irreversible
decision. Every tool that posts publicly, sends to another person on the
user's behalf or records a decision previews first and acts only on
`confirm: true`; `update_post` and `confirm_media_upload` change only the
user's own draft or upload, which the user can edit again.

ChatGPT Apps scan, 14 Nov 2026: `update_post` and `confirm_media_upload` are
destructive; `send_approval_reminder`, `decide_approval`,
`create_insight_share_link` and `create_content_plan` are open-world.
`test/annotations.test.ts` requires these hints.

| Tool | Title | RO | Destr. | Open | Why |
|---|---|---|---|---|---|
| `get_account_summary` | Get an account summary | yes | no | no | Reads the user's plan, limits, Credits, channels and storage. |
| `get_onboarding` | Get the setup checklist | yes | no | no | Reads which getting-started steps the workspace has done; changes nothing. |
| `list_pinterest_boards` | List Pinterest boards | yes | no | no | Reads one Pinterest channel's boards; changes nothing. |
| `list_channels` | List connected channels | yes | no | no | Reads the user's connected social channels (ids needed by every post tool). |
| `get_connect_link` | Get a link to connect a channel | yes | no | no | Returns a creatif.space link; the user connects the network themselves. |
| `get_credits` | Get plan, limits and Credits | yes | no | no | Reads plan limits and Credit balance. |
| `list_posts` | List posts | yes | no | no | Reads the workspace's posts. |
| `list_failed_posts` | List failed posts | yes | no | no | Reads the user's own posts that failed to publish in the last 30 days, with each failure's reason. |
| `get_post` | Get a post | yes | no | no | Reads one post and its review thread. |
| `draft_post` | Draft a post | no | no | no | Saves a private draft in creatif.space; never sends or spends Credits. |
| `update_post` | Update a post | no | yes | no | Edits a draft or a post awaiting approval; file_ids replaces its media (the media not listed is removed from the post). Nothing is sent. |
| `discard_draft` | Discard a draft | no | yes | no | Deletes a draft for good (preview, then confirm). |
| `schedule_post` | Schedule a draft | no | yes | yes | Queues a post to go public on social networks (preview, then confirm). |
| `schedule_posts` | Schedule several drafts at once | no | yes | yes | Queues up to 10 posts to go public on social networks, all or none, charging Credits (one preview, then confirm), exactly like schedule_post. |
| `publish_post` | Publish a draft now | no | yes | yes | Posts publicly on social networks now (preview, then confirm). |
| `retry_post` | Retry a failed post | no | yes | yes | Posts again publicly on the channels that failed (preview, then confirm). |
| `create_approval_link` | Create a client approval link | no | no | no | Creates a private review link for the user's client; posts nothing publicly. |
| `create_content_plan` | Create a Content Plan and email the approver | no | no | yes | Creates a plan and, on confirm, emails the approver (another person) a link to it (preview, then confirm). |
| `check_approval_status` | Check approval status | yes | no | no | Reads approval state of a post or link. |
| `send_approval_reminder` | Send an approval reminder | no | no | yes | Emails the client (another person) a reminder about their approval link. |
| `list_approval_links` | List approval links | yes | no | no | Reads the workspace's approval links. |
| `revoke_approval_link` | Revoke an approval link | no | yes | no | Revokes a client approval link for good (preview, then confirm); the same call again changes nothing. |
| `get_approval_audit` | Get the approval audit of a link | yes | no | no | Reads the decision record of one link. |
| `get_approval_history` | Get the approval history of a post | yes | no | no | Reads who approved one post and when. |
| `get_plan_calendar_link` | Get a Content Plan calendar feed link | yes | no | no | Returns a private ICS feed link. |
| `list_waiting_approvals` | List posts waiting for your approval | yes | no | no | Reads posts others sent this user to approve. |
| `decide_approval` | Approve or request changes on a post sent to you | no | yes | yes | Records an approval decision that cannot be taken back; approving sends the sender's post out publicly at its time (preview, then confirm). |
| `list_shared_with_me` | List reports shared with you | yes | no | no | Reads plans and reports shared with this user. |
| `request_media_upload` | Request a media upload URL | no | no | no | Returns a private upload URL for the user's own file. |
| `confirm_media_upload` | Confirm a media upload | no | yes | no | Adds the uploaded file to the user's private library; a file that fails the format check is deleted. |
| `list_files` | List library files | yes | no | no | Reads the user's media library. |
| `get_storage_usage` | Get media storage usage | yes | no | no | Reads storage used and the files that count towards it. |
| `keep_file` | Keep a file | no | no | no | Marks a library file to be kept; deletes nothing. |
| `unkeep_file` | Un-keep a file | no | yes | no | Lets storage clean-up delete the file later. |
| `get_insight_summary` | Get Insight numbers | yes | no | no | Reads the user's own post analytics. |
| `list_top_posts` | List top posts | yes | no | no | Reads the best-performing posts. |
| `get_best_times` | Get best times to post | yes | no | no | Reads when the user's audience engages most. |
| `get_insight_report_link` | Get an Insight PDF link | yes | no | no | Returns a short-lived private link to a PDF report. |
| `get_insight_csv_link` | Get an Insight CSV link | yes | no | no | Returns a short-lived private link to the user's own post numbers as CSV. |
| `create_insight_share_link` | Share an Insight report | no | no | yes | Creates a link anyone who has it can open without an account (and can email it to a recipient). |
| `revoke_insight_share_link` | Revoke a shared Insight report | no | yes | no | Turns a share link off for good. |
| `list_conversations` | List Engage conversations | yes | no | no | Reads comments and DMs on the user's channels. |
| `reply_to_conversation` | Reply to a comment or DM | no | yes | yes | Posts a reply on a social network (preview, then confirm). |
| `list_spaces` | List Spaces | yes | no | no | Reads the user's Spaces. |
| `create_space_from_files` | Create a draft Space from library files | no | no | no | Creates a private draft Space. |
| `publish_space` | Publish a Space | no | yes | yes | Makes a Space public on the web (preview, then confirm). |
| `list_galleries` | List Galleries | yes | no | no | Reads the user's Galleries (new name of list_spaces). |
| `publish_gallery` | Publish a Gallery | no | yes | yes | Makes a Gallery public on the web (preview, then confirm). |
| `get_share_plan_link` | Get a Share plan link | yes | no | no | Returns the fixed link only the client's approver can open after signing in. |
| `list_saved_captions` | List saved captions | yes | no | no | Reads the user's saved caption text. |
| `get_post_versions` | Get a post’s version history | yes | no | no | Reads what the client was shown for one post. |
| `get_notification_settings` | Get the user’s notification settings | yes | no | no | Reads the user's email and push preferences. |
| `update_notification_settings` | Turn creatif.space emails or push notifications on or off | no | no | no | Changes the user's own email and push preferences. |
| `send_feedback` | Send feedback to the creatif.space team | no | no | no | Sends the user's feedback to creatif.space only. |
| `list_clients` | List clients | yes | no | no | Reads the user's own client labels. |
| `list_hashtag_sets` | List hashtag sets | yes | no | no | Reads the user's own saved hashtag sets. |
| `create_client` | Create a client | no | no | no | Adds a label in the user's own workspace; nothing is sent to anyone. |
| `update_client` | Update a client | no | no | no | Changes a label in the user's own workspace; nothing is sent to anyone. |
| `delete_client` | Remove a client | no | yes | no | Removes a label for good; posts, channels and links stay. |
| `set_channel_clients` | Set the clients of a channel | no | no | no | Changes which labels a channel carries in the user's own workspace. |
| `get_report_settings` | Get Report emails settings | yes | no | no | Reads the user's own report schedule. |
| `update_report_settings` | Change Report emails settings | no | no | no | Turning it on emails the user's clients each month. |
| `list_client_reports` | List client reports | yes | no | no | Reads the user's own reports. |
| `get_client_report` | Get a client’s monthly report | yes | no | no | Reads (and on first open, assembles) a report from the user's own Insight. |
| `update_client_report` | Edit a client report | no | no | no | Changes the summary or visibility of the user's own report. |
| `send_client_report` | Email a client report now | no | no | yes | Emails the report link to the client's approver. |
| `list_blog_posts` | List a Blog’s posts | yes | no | no | Reads the user's own Blog posts. |
| `create_blog_post` | Write a Blog post | no | no | no | Saves a draft in the user's own Blog; nothing is public. |
| `update_blog_post` | Edit a Blog post | no | yes | no | Blocks replace the post's body. |
| `publish_blog_post` | Publish a Blog post | no | yes | yes | Puts the post on the user's public Blog. |
| `send_blog_post_for_approval` | Send a Blog post for approval | no | no | no | Puts the post on the user's own approval link; the user shares it. |
| `set_post_spaces` | Also add a social post to a Gallery or Blog | no | no | no | Chooses the user's own Spaces for a post. |
