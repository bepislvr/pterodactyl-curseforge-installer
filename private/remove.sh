#!/bin/bash
# Removal hook. Blueprint runs it only for `blueprint -remove modpackinstaller`, as the web server user (not root),
# from the panel directory, before it deletes the extension's files. Rebuilds, updates and `blueprint -upgrade` do
# not run it (see .claude/CLAUDE.md, "Key removal note and rename").
#
# It deletes this extension's own rows from the panel's settings table (the encrypted CurseForge API key), because
# the CurseForge API terms require deleting all copies of the key when access ends. It deletes no files and touches
# nothing else. If it fails, follow README.md, "Uninstalling".
php "${PTERODACTYL_DIRECTORY:-.}/.blueprint/extensions/modpackinstaller/private/forget-settings.php" \
  || echo "modpackinstaller: could not delete the extension's settings rows. See README.md, \"Uninstalling\"."
