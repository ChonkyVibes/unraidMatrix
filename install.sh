#!/bin/bash

# ╔══════════════════════════════════════════════════════════╗
# ║              MATRIX LOGIN — BRANDING CONFIG              ║
# ║         Edit these variables before running              ║
# ╚══════════════════════════════════════════════════════════╝

THEME="matrix"                          # Options: matrix, space, storm, cyber, amber, synthwave, minimal
INSTALL=true  # Set to false to restore your original login page

CUSTOM_SERVER_NAME="chonkyvibes"        # Name shown on the login screen
CUSTOM_SUBTITLE="Access Terminal"       # Typewriter text beneath the name
CUSTOM_ACCENT_COLOR="#00ff41"           # Main accent hex colour

# Space theme — nebula glow colours (ignored for other themes)
NEBULA_COLOR="#7b2fff"                  # Primary nebula colour
NEBULA2_COLOR="#ff2f7b"                 # Secondary nebula colour

# Storm theme — lightning bolt colour (ignored for other themes)
LIGHTNING_COLOR="#c8e8ff"              # Lightning/bolt colour

# Cyber theme — secondary glow colour (ignored for other themes)
GLOW_COLOR="#ff00ff"                   # Secondary glow/glitch colour (default: magenta)

# Synthwave theme — neon grid colour (ignored for other themes)
GRID_COLOR="#29d3ff"                   # Grid/horizon colour (default: cyan)

# ══════════════════════════════════════════════════════════════
#  Leave everything below this line alone
# ══════════════════════════════════════════════════════════════

GIT_REPO_URL="https://github.com/ChonkyVibes/unraidMatrix/"
LOGIN_FILE_PATH="/usr/local/emhttp/webGui/include/.login.php"
BACKUP_FILE_PATH="/usr/local/emhttp/webGui/include/.login_backup.php"
TEMP_DIR="/tmp/matrix_login"

hex_to_rgb() {
    local hex="${1#'#'}"
    printf '%d,%d,%d' \
        $((16#${hex:0:2})) \
        $((16#${hex:2:2})) \
        $((16#${hex:4:2}))
}

esc() { printf '%s\n' "$1" | sed 's/[[\.*^$()+?{|]/\\&/g'; }

if [ "$INSTALL" = true ]; then

    MATRIX_LOGIN_FILE="${THEME}_login.php"

    # Step 1: Back up original
    if [ ! -f "$BACKUP_FILE_PATH" ]; then
        echo "Backing up the original login file..."
        cp "$LOGIN_FILE_PATH" "$BACKUP_FILE_PATH"
        echo "Backup created at $BACKUP_FILE_PATH"
    else
        echo "Backup already exists at $BACKUP_FILE_PATH"
    fi

    # Step 2: Clone repo
    if [ -d "$TEMP_DIR" ]; then
        echo "Cleaning up existing temporary directory..."
        rm -rf "$TEMP_DIR"
    fi

    echo "Cloning the repository..."
    git clone "$GIT_REPO_URL" "$TEMP_DIR"
    if [ $? -ne 0 ]; then
        echo "Failed to clone the repository. Exiting."
        exit 1
    fi

    PATCHED_FILE="$TEMP_DIR/$MATRIX_LOGIN_FILE"

    if [ ! -f "$PATCHED_FILE" ]; then
        echo "Theme file '$MATRIX_LOGIN_FILE' not found in the repository."
        echo "Available themes:"
        ls "$TEMP_DIR"/*_login.php 2>/dev/null | sed 's|.*/||; s|_login\.php||'
        exit 1
    fi

    # Step 3: Apply branding
    echo "Applying branding to '$THEME' theme..."

    ACCENT_RGB=$(hex_to_rgb "$CUSTOM_ACCENT_COLOR")
    NEBULA_RGB=$(hex_to_rgb "$NEBULA_COLOR")
    NEBULA2_RGB=$(hex_to_rgb "$NEBULA2_COLOR")
    LIGHTNING_RGB=$(hex_to_rgb "$LIGHTNING_COLOR")
    GLOW_RGB=$(hex_to_rgb "$GLOW_COLOR")
    GRID_RGB=$(hex_to_rgb "$GRID_COLOR")

    sed -i "s|%%SERVER_NAME%%|$(esc "$CUSTOM_SERVER_NAME")|g"       "$PATCHED_FILE"
    sed -i "s|%%SUBTITLE_TEXT%%|$(esc "$CUSTOM_SUBTITLE")|g"        "$PATCHED_FILE"
    sed -i "s|%%ACCENT_COLOR%%|$(esc "$CUSTOM_ACCENT_COLOR")|g"     "$PATCHED_FILE"
    sed -i "s|%%ACCENT_RGB%%|$(esc "$ACCENT_RGB")|g"                "$PATCHED_FILE"
    sed -i "s|%%NEBULA_RGB%%|$(esc "$NEBULA_RGB")|g"                "$PATCHED_FILE"
    sed -i "s|%%NEBULA2_RGB%%|$(esc "$NEBULA2_RGB")|g"              "$PATCHED_FILE"
    sed -i "s|%%LIGHTNING_RGB%%|$(esc "$LIGHTNING_RGB")|g"          "$PATCHED_FILE"
    sed -i "s|%%GLOW_COLOR%%|$(esc "$GLOW_COLOR")|g"                "$PATCHED_FILE"
    sed -i "s|%%GLOW_RGB%%|$(esc "$GLOW_RGB")|g"                    "$PATCHED_FILE"
    sed -i "s|%%GRID_COLOR%%|$(esc "$GRID_COLOR")|g"                "$PATCHED_FILE"
    sed -i "s|%%GRID_RGB%%|$(esc "$GRID_RGB")|g"                    "$PATCHED_FILE"

    # Step 4: Install
    echo "Installing '$THEME' theme..."
    cp "$PATCHED_FILE" "$LOGIN_FILE_PATH"
    echo "Login page installed successfully."

    # Step 5: Clean up
    echo "Cleaning up..."
    rm -rf "$TEMP_DIR"

    echo ""
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
    echo "  Theme    : $THEME"
    echo "  Name     : $CUSTOM_SERVER_NAME"
    echo "  Subtitle : $CUSTOM_SUBTITLE"
    echo "  Accent   : $CUSTOM_ACCENT_COLOR  rgb($ACCENT_RGB)"
    [ "$THEME" = "space" ]     && echo "  Nebula 1 : $NEBULA_COLOR   rgb($NEBULA_RGB)"
    [ "$THEME" = "space" ]     && echo "  Nebula 2 : $NEBULA2_COLOR   rgb($NEBULA2_RGB)"
    [ "$THEME" = "storm" ]     && echo "  Lightning: $LIGHTNING_COLOR   rgb($LIGHTNING_RGB)"
    [ "$THEME" = "cyber" ]     && echo "  Glow     : $GLOW_COLOR   rgb($GLOW_RGB)"
    [ "$THEME" = "synthwave" ] && echo "  Grid     : $GRID_COLOR   rgb($GRID_RGB)"
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"

else

    if [ -f "$BACKUP_FILE_PATH" ]; then
        echo "Restoring the original login file from backup..."
        cp "$BACKUP_FILE_PATH" "$LOGIN_FILE_PATH"
        echo "Original login file restored successfully."
    else
        echo "Backup file not found. Cannot restore the original login file."
        exit 1
    fi

fi
