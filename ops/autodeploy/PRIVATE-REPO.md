# Making the API repo private (steps, not done yet)

Rizal creates the key entry on GitHub and switches the repo; the server steps need his yes. Order matters:
the server first, GitHub last. Until step 5 everything keeps working as today.

## 1. A read-only key on the server (aaPanel terminal, root)

```bash
ssh-keygen -t ed25519 -N '' -C cs-api-deploy -f /root/.ssh/cs_api_deploy
cat >> /root/.ssh/config <<'EOF'

Host gh-api
  HostName github.com
  User git
  IdentityFile /root/.ssh/cs_api_deploy
  IdentitiesOnly yes
EOF
chmod 600 /root/.ssh/config
cat /root/.ssh/cs_api_deploy.pub
```

Only the `.pub` line leaves the server.

## 2. GitHub (Rizal)

creatif.space-api › Settings › Deploy keys › Add deploy key: paste the `.pub` line, name `vps-read`,
**Allow write access off**.

## 3. Point the server at it, repo still public

```bash
git ls-remote git@gh-api:creatifren/creatif.space-api.git refs/heads/main      # must print a sha
grep -n "github.com" /root/deploy-api.sh /root/deploy-csmcp.sh                 # any other public address?
git -C <API folder> remote -v                                                  # the folder deploy-api.sh pulls in
git -C <API folder> remote set-url origin git@gh-api:creatifren/creatif.space-api.git
cp /etc/cs-deploy.env /etc/cs-deploy.env.bak-$(date +%Y%m%d)
sed -i 's#^API_URL=.*#API_URL=git@gh-api:creatifren/creatif.space-api.git#' /etc/cs-deploy.env
```

If the pull in the API folder runs as another user than root, that user needs the key and alias too.

## 4. Prove it before switching

Merge one small change (a doc) and wait until https://api.creatif.space/deploy-status.json shows it `live`.

## 5. Switch (Rizal)

Settings › General › Danger Zone › Change visibility › Private. Then merge one more small change and check
`live` again.

## What stops being free or public

- **GitHub Actions:** free for public repos. Private, the PR tests use the account's included minutes. Look at
  the minutes of a normal week first (Settings › Billing), or tests can stop when they run out.
- `install.sh` through `raw.githubusercontent.com` answers 404: copy the files from the API folder instead.
- The MCP Registry entry and other directories link to this repo as the source: the link dies for visitors.
  Decide first: keep the link out, or move `mcp/` to its own public repo.
- History that was public may have been copied. Private does not undo that.

## Back out

Make the repo public again, or restore `/etc/cs-deploy.env.bak-*` and set the old `origin`.
