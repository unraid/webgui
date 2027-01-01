#!/bin/bash
set -euo pipefail
IFS=$'\n\t'

# Generate PR plugin file for Unraid
# Usage: ./generate-pr-plugin.sh <version> <pr_number> <commit_sha> <local_tarball> <remote_tarball> <txz_url> [plugin_url]
#
# The tarball payload contains:
#   pr.patch          unified diff of all changed TEXT files (system-relative paths, apply with patch -p1 at /)
#   binary/<path>     whole copies of changed BINARY files (cannot be diffed)
#   binary_files.txt  list of binary paths (system-relative)
#
# Install applies pr.patch with `patch`, so several PR plugins can stack on the
# same file as long as their hunks do not overlap. Binaries fall back to a
# whole-file replace, guarded so two plugins never fight over the same binary.
#
# Before the first PR plugin changes a file, install saves the server's own copy.
# Update and removal restore that copy, never one built from a git tag: the newest
# public tag can be older than the release that the server runs.

VERSION=$1
PR_NUMBER=$2
COMMIT_SHA=$3
LOCAL_TARBALL=$4  # Local file for SHA calculation
REMOTE_TARBALL=$5  # Remote filename for download
TXZ_URL=$6
PLUGIN_URL=${7:-""}  # Optional plugin URL for updates

if [ -z "$VERSION" ] || [ -z "$PR_NUMBER" ] || [ -z "$COMMIT_SHA" ] || [ -z "$LOCAL_TARBALL" ] || [ -z "$REMOTE_TARBALL" ] || [ -z "$TXZ_URL" ]; then
    echo "Usage: $0 <version> <pr_number> <commit_sha> <local_tarball> <remote_tarball> <txz_url> [plugin_url]"
    exit 1
fi

# If no plugin URL provided, generate one based on R2 location
if [ -z "$PLUGIN_URL" ]; then
    # Extract base URL from TXZ_URL and use consistent filename
    PLUGIN_URL="${TXZ_URL%.tar.gz}.plg"
fi

# Use consistent filename (no version in filename, version is inside the plugin)
PLUGIN_NAME="webgui-pr-${PR_NUMBER}.plg"
TARBALL_SHA256=$(sha256sum "$LOCAL_TARBALL" | awk '{print $1}')

echo "Generating plugin: $PLUGIN_NAME"
echo "Tarball SHA256: $TARBALL_SHA256"

# Shared by the install, update and removal scripts below.
ORIGINALS_CODE=$(mktemp)
trap 'rm -f "$ORIGINALS_CODE"' EXIT
cat > "$ORIGINALS_CODE" << 'EOF'
# The server's own copies of files that PR plugins changed. /var/local is in RAM,
# like the WebGUI files, so a reboot resets both and nothing stale is restored.
STATE="/var/local/webgui-pr"
ACTIVE="$STATE/active"   # one marker per PR plugin applied since boot

save_original() {
    [ -e "$STATE/orig/$1" ] || [ -e "$STATE/absent/$1" ] && return 0
    if [ -e "/$1" ]; then
        # Move a finished copy into place, so a failed one is never restored.
        mkdir -p "$(dirname "$STATE/orig/$1")" && cp -p "/$1" "$STATE/copying" && mv "$STATE/copying" "$STATE/orig/$1"
    else
        mkdir -p "$(dirname "$STATE/absent/$1")" && : > "$STATE/absent/$1"
    fi
}

restore_originals() {   # $1: file that lists system-relative paths
    [ -f "$1" ] || return 0
    while IFS= read -r sys; do
        [ -n "$sys" ] || continue
        if [ -e "$STATE/orig/$sys" ]; then
            mkdir -p "$(dirname "/$sys")"; cp -fp "$STATE/orig/$sys" "/$sys"
        elif [ -e "$STATE/absent/$sys" ]; then
            rm -f "/$sys"
        fi
    done < "$1"
}

# Undo this plugin's changes and keep those of the other PR plugins.
roll_back() {
    [ -e "$ACTIVE/$PLUGIN_ID" ] || return 0   # not applied since boot
    for list in "$PLUGIN_DIR/text_files.txt" "$PLUGIN_DIR/binary_files.txt"; do
        restore_originals "$list"
    done
    rm -f "$ACTIVE/$PLUGIN_ID"

    # Other patches may share a file with this one. Restore their files too, so
    # that each patch applies in full.
    for other in /boot/config/plugins/webgui-pr-*; do
        [ -e "$ACTIVE/$(basename "$other")" ] && restore_originals "$other/text_files.txt"
    done
    for other in /boot/config/plugins/webgui-pr-*; do
        [ -f "$other/applied.patch" ] && [ "$other" != "$PLUGIN_DIR" ] || continue
        # A plugin from an older build has no marker, but it ships its own originals.
        [ -e "$ACTIVE/$(basename "$other")" ] || [ -d "$other/orig" ] || continue
        # Non-blocking: all patches passed dry-run at install time, so failure here
        # is a rare edge case worth surfacing rather than swallowing.
        if ! patch -p1 -d / --forward --batch --no-backup-if-mismatch -r - < "$other/applied.patch" >/dev/null 2>&1; then
            echo "⚠️  Warning: could not re-apply $(basename "$other")'s changes; reinstall it or reboot to restore them"
            logger -t webgui-pr "re-apply of $(basename "$other") patch failed during $PLUGIN_ID rollback"
        fi
        # Re-applying the patch recreates any new files at 0644; restore modes.
        if [ -f "$other/modes.txt" ]; then
            while read -r mode sys; do
                [ -n "$mode" ] && [ -n "$sys" ] || continue
                [ -e "/$sys" ] && chmod "$mode" "/$sys"
            done < "$other/modes.txt"
        fi
    done

    # Forget copies no PR plugin needs, so a later install saves the current file.
    cat "$PLUGIN_DIR/text_files.txt" "$PLUGIN_DIR/binary_files.txt" 2>/dev/null | while IFS= read -r sys; do
        [ -n "$sys" ] || continue
        for other in "$ACTIVE"/*; do
            [ -e "$other" ] || continue
            grep -qxF "$sys" "/boot/config/plugins/$(basename "$other")/text_files.txt" 2>/dev/null && continue 2
        done
        rm -f "$STATE/orig/$sys" "$STATE/absent/$sys"
    done
}
EOF

cat > "$PLUGIN_NAME" << 'EOF'
<?xml version='1.0' standalone='yes'?>
<!DOCTYPE PLUGIN [
  <!ENTITY name "webgui-pr-PR_PLACEHOLDER">
  <!ENTITY version "VERSION_PLACEHOLDER">
  <!ENTITY author "unraid">
  <!ENTITY pluginURL "PLUGIN_URL_PLACEHOLDER">
  <!ENTITY tarball "REMOTE_TARBALL_PLACEHOLDER">
  <!ENTITY sha256 "SHA256_PLACEHOLDER">
  <!ENTITY pr "PR_PLACEHOLDER">
  <!ENTITY commit "COMMIT_PLACEHOLDER">
  <!ENTITY github "https://github.com/unraid/webgui">
]>

<PLUGIN name="&name;-&version;"
        author="&author;"
        version="&version;"
        pluginURL="&pluginURL;"
        min="7.1.0"
        icon="wrench"
        support="&github;/pull/&pr;">

<CHANGES>
##&version;
- Test build for PR #&pr; (commit &commit;)
- Applies the PR's changes as a patch, so multiple PR test plugins can be
  installed together as long as they do not edit the same lines
- Changes are reversed when the plugin is removed
</CHANGES>

<!-- FILE sections run in the listed order -->

<!-- If this is an update: restore the server's own files first -->
<FILE Run="/bin/bash" Method="install">
<INLINE>
<![CDATA[
echo "===================================="
echo "WebGUI PR Test Plugin Update"
echo "===================================="
echo "Version: VERSION_PLACEHOLDER"
echo ""

PLUGIN_ID="webgui-pr-PR_PLACEHOLDER"
PLUGIN_DIR="/boot/config/plugins/$PLUGIN_ID"
MANIFEST="$PLUGIN_DIR/installed_files.txt"
PATCH_APPLIED="$PLUGIN_DIR/applied.patch"
PAYLOAD="$PLUGIN_DIR/payload"

mkdir -p "$PLUGIN_DIR"

ORIGINALS_CODE_PLACEHOLDER

# An older build of this plugin may still be applied. It kept no copy of the
# server's files, so reverse its patch. Its packaged originals are the last resort.
if [ -d "$PLUGIN_DIR/orig" ] && [ -s "$PATCH_APPLIED" ]; then
    echo "Reversing the previous build's text changes..."
    if patch -p1 -d / -R --dry-run --force < "$PATCH_APPLIED" >/dev/null 2>&1; then
        patch -p1 -d / -R --force --no-backup-if-mismatch < "$PATCH_APPLIED" >/dev/null
    else
        while IFS= read -r sys; do
            [ -n "$sys" ] || continue
            if [ -f "$PLUGIN_DIR/orig/$sys" ]; then cp -f "$PLUGIN_DIR/orig/$sys" "/$sys"; else rm -f "/$sys"; fi
        done < "$PLUGIN_DIR/text_files.txt"
    fi
    echo "⚠️  Reboot once after this update. The older build may have replaced this release's files."
fi
# Older builds also list their binary backups here. New entries name no backup.
if [ -f "$MANIFEST" ]; then
    while IFS='|' read -r system_file backup_file; do
        [ -n "$system_file" ] || continue
        if [ "$backup_file" == "NEW" ]; then
            rm -f "$system_file"
        elif [ -f "$backup_file" ]; then
            cp -fp "$backup_file" "$system_file"
        fi
    done < "$MANIFEST"
fi
roll_back

rm -f "$PATCH_APPLIED" "$PLUGIN_DIR/modes.txt"
rm -rf "$PLUGIN_DIR/orig" "$PLUGIN_DIR/backups"
: > "$PLUGIN_DIR/text_files.txt"
: > "$PLUGIN_DIR/binary_files.txt"
: > "$MANIFEST"
rm -rf "$PAYLOAD"
echo "Ready for fresh install of PR files."
]]>
</INLINE>
</FILE>

<!-- Create plugin directories -->
<FILE Run="/bin/bash" Method="install">
<INLINE>
<![CDATA[
echo "===================================="
echo "WebGUI PR Test Plugin Installation"
echo "===================================="
echo "Version: VERSION_PLACEHOLDER"
echo "PR: #PR_PLACEHOLDER"
echo "Commit: COMMIT_PLACEHOLDER"
echo ""
]]>
</INLINE>
</FILE>

<!-- Download tarball from GitHub/R2 -->
<FILE Name="/boot/config/plugins/webgui-pr-PR_PLACEHOLDER/REMOTE_TARBALL_PLACEHOLDER">
<URL>TXZ_URL_PLACEHOLDER</URL>
<SHA256>&sha256;</SHA256>
</FILE>

<!-- Apply patch + install binaries -->
<FILE Run="/bin/bash" Method="install">
<INLINE>
<![CDATA[
PLUGIN_ID="webgui-pr-PR_PLACEHOLDER"
PLUGIN_DIR="/boot/config/plugins/$PLUGIN_ID"
MANIFEST="$PLUGIN_DIR/installed_files.txt"
PATCH_APPLIED="$PLUGIN_DIR/applied.patch"
TARBALL="$PLUGIN_DIR/REMOTE_TARBALL_PLACEHOLDER"
PAYLOAD="$PLUGIN_DIR/payload"

echo "Extracting payload..."
rm -rf "$PAYLOAD"
mkdir -p "$PAYLOAD"
tar -xzf "$TARBALL" -C "$PAYLOAD" --no-same-owner
: > "$MANIFEST"

ORIGINALS_CODE_PLACEHOLDER

# ---- Text changes: apply unified diff -------------------------------------
if [ -s "$PAYLOAD/pr.patch" ]; then
    echo "Checking patch applies cleanly..."
    if ! patch -p1 -d / --dry-run --forward --batch < "$PAYLOAD/pr.patch" > /tmp/pr_patch_check.txt 2>&1; then
        echo ""
        echo "❌ Install aborted: this PR's changes do not apply cleanly."
        echo "   Another installed PR plugin likely edits the same lines."
        echo "------------------------------------------------------------"
        grep -Ei 'FAILED|can.t find file|hunk' /tmp/pr_patch_check.txt || cat /tmp/pr_patch_check.txt
        echo "------------------------------------------------------------"
        echo "Remove the conflicting webgui-pr-* plugin and try again."
        rm -f /tmp/pr_patch_check.txt
        exit 1
    fi
    rm -f /tmp/pr_patch_check.txt
    echo "Applying patch..."
    while IFS= read -r sys; do
        [ -n "$sys" ] || continue
        save_original "$sys" || { echo "❌ Install aborted: could not save /$sys."; exit 1; }
    done < "$PAYLOAD/text_files.txt"
    cp -f "$PAYLOAD/text_files.txt" "$PLUGIN_DIR/text_files.txt"
    cp -f "$PAYLOAD/pr.patch" "$PATCH_APPLIED"
    mkdir -p "$ACTIVE"; : > "$ACTIVE/$PLUGIN_ID"
    patch -p1 -d / --forward --batch --no-backup-if-mismatch < "$PAYLOAD/pr.patch"
    echo "✅ Patch applied"
fi

# ---- Binary changes: whole-file replace (cannot be merged) -----------------
if [ -s "$PAYLOAD/binary_files.txt" ]; then
    # Guard: a binary may only be managed by one PR plugin at a time
    while IFS= read -r sys; do
        [ -n "$sys" ] || continue
        for other in /boot/config/plugins/webgui-pr-*; do
            [ -d "$other" ] || continue
            [ "$other" == "$PLUGIN_DIR" ] && continue
            if [ -f "$other/installed_files.txt" ] && grep -q "^/$sys|" "$other/installed_files.txt"; then
                echo "❌ Install aborted: binary /$sys is already managed by $(basename "$other")."
                echo "   Remove that plugin first: plugin remove $(basename "$other").plg"
                exit 1
            fi
        done
    done < "$PAYLOAD/binary_files.txt"

    cp -f "$PAYLOAD/binary_files.txt" "$PLUGIN_DIR/binary_files.txt"
    mkdir -p "$ACTIVE"; : > "$ACTIVE/$PLUGIN_ID"
    while IFS= read -r sys; do
        [ -n "$sys" ] || continue
        SYS="/$sys"
        save_original "$sys" || { echo "❌ Install aborted: could not save /$sys."; exit 1; }
        echo "$SYS|" >> "$MANIFEST"   # the guard above reads this file
        mkdir -p "$(dirname "$SYS")"
        cp -f "$PAYLOAD/binary/$sys" "$SYS"
        echo "Installed binary: $SYS"
    done < "$PAYLOAD/binary_files.txt"
fi

# ---- Restore file modes ----------------------------------------------------
# Unified diffs carry no permission bits, so patched/new text files land 0644
# and lose any exec bit. Re-apply the modes recorded at build time. Persist
# modes.txt so rolling back another PR plugin can restore them too.
if [ -f "$PAYLOAD/modes.txt" ]; then
    cp -f "$PAYLOAD/modes.txt" "$PLUGIN_DIR/modes.txt"
    while read -r mode sys; do
        [ -n "$mode" ] && [ -n "$sys" ] || continue
        [ -e "/$sys" ] && chmod "$mode" "/$sys"
    done < "$PAYLOAD/modes.txt"
    echo "✅ File modes restored"
fi

# ---- Restart patched nchan publishers --------------------------------------
# nchan publishers (scripts under .../nchan/) are long-running loops. The running
# process keeps executing the OLD script after we patch it on disk - and a browser
# reload won't fix it, because DefaultPageLayout only (re)launches a publisher that
# is NOT already running. So a patched publisher would keep streaming stale output
# until every tab closes and monitor_nchan idle-reaps it. Kill the ones this PR
# touched; DefaultPageLayout respawns them with the new code on the next page load.
# Safe: monitor_nchan kills these routinely, and subscribers stay connected and
# resume from the respawned publisher (matches the ResetTZ.php reload pattern).
if [ -s "$PAYLOAD/text_files.txt" ]; then
    grep -aoE '/nchan/[^/]+$' "$PAYLOAD/text_files.txt" 2>/dev/null | sed 's#^/##' | sort -u | while IFS= read -r rel; do
        [ -n "$rel" ] || continue
        if pkill -f "$rel" 2>/dev/null; then echo "Restarted nchan publisher: $rel"; fi
    done
fi

# ---- Reactivate overlaid system daemons ------------------------------------
# The patch is applied late (on install, and at boot AFTER rc.M has already
# started these daemons with the stock config), so config we just overlaid does
# not take effect until the matching daemon is bounced — a plain reboot alone
# does not help because the plugin re-applies after rc.M each time. Restart the
# affected daemons here (after modes are restored, so their rc scripts are
# executable). Keep this to daemons that are safe to bounce live. Paths in
# text_files.txt are the packaged layout (etc/rc.d/* maps to usr/local/etc/rc.d/*).
if [ -s "$PAYLOAD/text_files.txt" ]; then
    # elogind owns the physical power key unless a drop-in tells it to ignore it;
    # it only reads logind.conf.d/ at startup, so reload it when that changes.
    if grep -qE 'etc/elogind/|rc\.d/rc\.elogind$' "$PAYLOAD/text_files.txt" && [ -x /etc/rc.d/rc.elogind ]; then
        echo "Reloading elogind (session/power-key policy changed)..."
        /etc/rc.d/rc.elogind restart >/dev/null 2>&1 || true
    fi
    # rc.acpid installs Unraid's ACPI handler over the stock one at (re)start.
    if grep -qE 'etc/acpi/|rc\.d/rc\.acpid$' "$PAYLOAD/text_files.txt" && [ -x /etc/rc.d/rc.acpid ]; then
        echo "Restarting acpid (ACPI handler changed)..."
        /etc/rc.d/rc.acpid restart >/dev/null 2>&1 || true
    fi
fi
echo ""
echo "✅ Installation complete for PR #PR_PLACEHOLDER"
echo "⚠️  This is a TEST plugin — remove it before applying production updates"
echo "⚠️  A reboot may be required for some changes to take effect"
]]>
</INLINE>
</FILE>

<!-- Add a banner to warn user this plugin is installed -->
<FILE Name="/usr/local/emhttp/plugins/webgui-pr-PR_PLACEHOLDER/Banner-PR_PLACEHOLDER.page">
<INLINE>
<![CDATA[
Menu='Buttons'
Link='nav-user'
---
<script>
  $(function() {
    // Check for updates (non-dismissible)
    caPluginUpdateCheck("webgui-pr-PR_PLACEHOLDER.plg", {noDismiss: true},function(result){
      try {
        let json = JSON.parse(result);
        if ( ! json.version ) {
          addBannerWarning("Note: webgui-pr-PR_PLACEHOLDER has either been merged or removed");
        }
      } catch(e) {}
    });

    // Create banner with uninstall link (nondismissible)
    let bannerMessage = "Modified GUI installed via <b>webgui-pr-PR_PLACEHOLDER</b> plugin. " +
                       "<a onclick='uninstallPRPlugin()' style='cursor: pointer; text-decoration: underline;'>Click here to uninstall</a>";

    // true = warning style, true = non-dismissible
    addBannerWarning(bannerMessage, true, true);

    // Define uninstall function
    window.uninstallPRPlugin = function() {
      swal({
        title: "Uninstall PR Test Plugin?",
        text: "This will reverse all of this PR's changes and remove the test plugin.",
        type: "warning",
        showCancelButton: true,
        confirmButtonText: "Yes, uninstall",
        cancelButtonText: "Cancel",
        closeOnConfirm: false,
        showLoaderOnConfirm: true
      }, function(isConfirm) {
        if (isConfirm) {
          openPlugin("plugin remove webgui-pr-PR_PLACEHOLDER.plg", "Removing PR Test Plugin", "", "refresh");
        }
      });
    };
  });
</script>
]]>
</INLINE>
</FILE>

<!-- Removal script -->
<FILE Run="/bin/bash" Method="remove">
<INLINE>
<![CDATA[
echo "===================================="
echo "WebGUI PR Test Plugin Removal"
echo "===================================="
echo ""

PLUGIN_ID="webgui-pr-PR_PLACEHOLDER"
PLUGIN_DIR="/boot/config/plugins/$PLUGIN_ID"

ORIGINALS_CODE_PLACEHOLDER

echo "Restoring this server's own files..."
roll_back
if [ -f "$PLUGIN_DIR/text_files.txt" ]; then
    # Restart any nchan publishers this PR patched so the live process drops the
    # patched code and respawns from the restored original on the next page load
    # (long-running publishers don't pick up the on-disk change until killed).
    grep -aoE '/nchan/[^/]+$' "$PLUGIN_DIR/text_files.txt" 2>/dev/null | sed 's#^/##' | sort -u | while IFS= read -r rel; do
        [ -n "$rel" ] || continue
        if pkill -f "$rel" 2>/dev/null; then echo "Restarted nchan publisher: $rel"; fi
    done
fi

echo "Cleaning up plugin files..."
rm -rf "/usr/local/emhttp/plugins/webgui-pr-PR_PLACEHOLDER"
rm -rf "$PLUGIN_DIR"

echo ""
echo "✅ Plugin removed successfully"
echo "⚠️  A reboot may be required to fully clear all changes"
]]>
</INLINE>
</FILE>

</PLUGIN>
EOF

sed -e '/^ORIGINALS_CODE_PLACEHOLDER$/{' -e "r $ORIGINALS_CODE" -e 'd' -e '}' "$PLUGIN_NAME" > "$PLUGIN_NAME.tmp"
mv "$PLUGIN_NAME.tmp" "$PLUGIN_NAME"

# Replace placeholders (compatible with both Linux and macOS)
if [[ "$OSTYPE" == "darwin"* ]]; then
    # macOS requires backup extension with -i
    sed -i '' "s/VERSION_PLACEHOLDER/${VERSION}/g" "$PLUGIN_NAME"
    sed -i '' "s/REMOTE_TARBALL_PLACEHOLDER/${REMOTE_TARBALL}/g" "$PLUGIN_NAME"
    sed -i '' "s/SHA256_PLACEHOLDER/${TARBALL_SHA256}/g" "$PLUGIN_NAME"
    sed -i '' "s/PR_PLACEHOLDER/${PR_NUMBER}/g" "$PLUGIN_NAME"
    sed -i '' "s/COMMIT_PLACEHOLDER/${COMMIT_SHA}/g" "$PLUGIN_NAME"
    sed -i '' "s|TXZ_URL_PLACEHOLDER|${TXZ_URL}|g" "$PLUGIN_NAME"
    sed -i '' "s|PLUGIN_URL_PLACEHOLDER|${PLUGIN_URL}|g" "$PLUGIN_NAME"
else
    # Linux sed
    sed -i "s/VERSION_PLACEHOLDER/${VERSION}/g" "$PLUGIN_NAME"
    sed -i "s/REMOTE_TARBALL_PLACEHOLDER/${REMOTE_TARBALL}/g" "$PLUGIN_NAME"
    sed -i "s/SHA256_PLACEHOLDER/${TARBALL_SHA256}/g" "$PLUGIN_NAME"
    sed -i "s/PR_PLACEHOLDER/${PR_NUMBER}/g" "$PLUGIN_NAME"
    sed -i "s/COMMIT_PLACEHOLDER/${COMMIT_SHA}/g" "$PLUGIN_NAME"
    sed -i "s|TXZ_URL_PLACEHOLDER|${TXZ_URL}|g" "$PLUGIN_NAME"
    sed -i "s|PLUGIN_URL_PLACEHOLDER|${PLUGIN_URL}|g" "$PLUGIN_NAME"
fi

echo "Plugin generated: $PLUGIN_NAME"
