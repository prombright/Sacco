# Deploying

How the live site is deployed, set up on a new server, and checked afterwards is in
[TECHNICAL.md, section 18](TECHNICAL.md#18-deployment).

In short:

1. Test on localhost.
2. In `frontend/`, run `npm run build`. It writes the live build, `frontend/dist-live`.
3. Commit the change together with `frontend/dist-live`, and push to `main`.
4. In cPanel, Git Version Control: "Update from Remote", then "Deploy HEAD Commit".

`.cpanel.yml` runs `tools/deploy-staffsacco.sh`. The server never builds the app. The script refuses
to deploy a `dist-live` built from older code than the commit, and changes nothing when it does.
