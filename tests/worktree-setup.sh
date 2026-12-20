#!/usr/bin/env bash
# Run with bash tests/worktree-setup.sh. Use real Git worktrees and stub installs.
set -euo pipefail

cd "$(git rev-parse --show-toplevel)"
hook="$(php -r 'echo json_decode(file_get_contents(".codex/hooks.json"), true, flags: JSON_THROW_ON_ERROR)["hooks"]["SessionStart"][0]["hooks"][0]["command"];')"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
main="$tmp/main"
mkdir -p "$main/bin" "$main/storage/logs" "$tmp/tools"
cp bin/worktree-setup "$main/bin/"
touch "$main/.env.example" "$main/artisan" "$main/storage/logs/.gitignore"
git init -q "$main"
git -C "$main" add .
git -C "$main" -c user.name=Test -c user.email=test@example.com commit -qm 'test: prepare worktree fixture'

cat > "$tmp/tools/composer" <<'STUB'
#!/bin/sh
mkdir -p vendor database
touch vendor/autoload.php storage/oauth-private.key
STUB
cat > "$tmp/tools/npm" <<'STUB'
#!/bin/sh
mkdir -p node_modules public/build
touch public/build/manifest.json
STUB
chmod +x "$tmp/tools/"*
export PATH="$tmp/tools:$PATH"

cd "$main"
[[ -z "$(sh -c "$hook")" && ! -e .env ]]
for dir in first second; do
    tree="$tmp/$dir/pricore"
    git -C "$main" worktree add -q --detach "$tree" HEAD
    cd "$tree/bin"
    [[ "$(sh -c "$hook")" == *"is ready."* ]]
    [[ -z "$(sh -c "$hook")" ]]
done

for key in SERVER_PORT VITE_PORT REVERB_PORT REDIS_PREFIX CACHE_PREFIX HORIZON_PREFIX SESSION_COOKIE; do
    first="$(grep "^$key=" "$tmp/first/pricore/.env")"
    second="$(grep "^$key=" "$tmp/second/pricore/.env")"
    [[ "$first" != "$second" ]] || { echo "Duplicate $key" >&2; exit 1; }
done

# Simulate a worktree prepared by the old script, with a custom cache prefix.
cd "$tmp/second/pricore"
cookie="$(grep '^SESSION_COOKIE=' .env)"
sed -i.bak -e 's/^SESSION_COOKIE=.*/SESSION_COOKIE="pricore-pricore-session"/' \
    -e 's/^CACHE_PREFIX=.*/CACHE_PREFIX="custom"/' .env
rm storage/logs/pricore-worktree-ready
echo existing > database/database.sqlite
[[ "$(sh -c "$hook")" == *"is ready."* ]]
[[ "$(grep '^SESSION_COOKIE=' .env)" == "$cookie" ]]
grep -qx 'CACHE_PREFIX="custom"' .env
grep -qx existing database/database.sqlite
