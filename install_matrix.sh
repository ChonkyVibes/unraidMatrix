#!/bin/bash

# ╔══════════════════════════════════════════════════════════╗
# ║              MATRIX LOGIN — BRANDING CONFIG              ║
# ║         Edit these variables before running              ║
# ╚══════════════════════════════════════════════════════════╝

CUSTOM_SERVER_NAME="chonkyvibe"        # Name shown on the login screen
CUSTOM_SUBTITLE="Access Terminal"       # Typewriter text beneath the name
CUSTOM_ACCENT_COLOR="#00ff41"           # Hex colour for rain + UI (default Matrix green)
INSTALL=true  # Set to false to restore your original login page

# ══════════════════════════════════════════════════════════════
#  Leave everything below this line alone
# ══════════════════════════════════════════════════════════════

GIT_REPO_URL="https://github.com/Scout-lander/unraidMatrix/"
MATRIX_LOGIN_FILE="matrix_login.php"
LOGIN_FILE_PATH="/usr/local/emhttp/webGui/include/.login.php"
BACKUP_FILE_PATH="/usr/local/emhttp/webGui/include/.login_backup.php"
TEMP_DIR="/tmp/matrix_login"

# Convert hex colour to R,G,B for rgba() usage
hex_to_rgb() {
    local hex="${1#'#'}"
    printf '%d,%d,%d' \
        $((16#${hex:0:2})) \
        $((16#${hex:2:2})) \
        $((16#${hex:4:2}))
}

if [ "$INSTALL" = true ]; then

    # Step 1: Back up the original login file
    if [ ! -f "$BACKUP_FILE_PATH" ]; then
        echo "Backing up the original login file..."
        cp "$LOGIN_FILE_PATH" "$BACKUP_FILE_PATH"
        echo "Backup created at $BACKUP_FILE_PATH"
    else
        echo "Backup already exists at $BACKUP_FILE_PATH"
    fi

    # Step 2: Clone the Git repository
    if [ -d "$TEMP_DIR" ]; then
        echo "Cleaning up existing temporary directory..."
        rm -rf "$TEMP_DIR"
    fi

    echo "Cloning the Matrix login repository..."
    git clone "$GIT_REPO_URL" "$TEMP_DIR"
    if [ $? -ne 0 ]; then
        echo "Failed to clone the repository. Exiting."
        exit 1
    fi

    PATCHED_FILE="$TEMP_DIR/$MATRIX_LOGIN_FILE"

    if [ ! -f "$PATCHED_FILE" ]; then
        echo "Matrix login file not found in the repository. Exiting."
        exit 1
    fi

    # Step 3: Apply branding — replace placeholders in the PHP template
    echo "Applying branding..."

    ACCENT_RGB=$(hex_to_rgb "$CUSTOM_ACCENT_COLOR")

    # Escape values for sed
    SAFE_NAME=$(printf '%s\n' "$CUSTOM_SERVER_NAME" | sed 's/[[\.*^$()+?{|]/\\&/g')
    SAFE_SUBTITLE=$(printf '%s\n' "$CUSTOM_SUBTITLE" | sed 's/[[\.*^$()+?{|]/\\&/g')
    SAFE_COLOR=$(printf '%s\n' "$CUSTOM_ACCENT_COLOR" | sed 's/[[\.*^$()+?{|]/\\&/g')
    SAFE_RGB=$(printf '%s\n' "$ACCENT_RGB" | sed 's/[[\.*^$()+?{|]/\\&/g')

    sed -i "s|%%SERVER_NAME%%|$SAFE_NAME|g"       "$PATCHED_FILE"
    sed -i "s|%%SUBTITLE_TEXT%%|$SAFE_SUBTITLE|g" "$PATCHED_FILE"
    sed -i "s|%%ACCENT_COLOR%%|$SAFE_COLOR|g"     "$PATCHED_FILE"
    sed -i "s|%%ACCENT_RGB%%|$SAFE_RGB|g"         "$PATCHED_FILE"

    # Step 4: Install
    echo "Installing patched login file..."
    cp "$PATCHED_FILE" "$LOGIN_FILE_PATH"
    echo "Matrix login installed successfully."

    # Step 5: Clean up
    echo "Cleaning up..."
    rm -rf "$TEMP_DIR"

    echo ""
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
    echo "  Installed with branding:"
    echo "  Name     : $CUSTOM_SERVER_NAME"
    echo "  Subtitle : $CUSTOM_SUBTITLE"
    echo "  Colour   : $CUSTOM_ACCENT_COLOR  rgb($ACCENT_RGB)"
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"

else

    # Restore the backup
    if [ -f "$BACKUP_FILE_PATH" ]; then
        echo "Restoring the original login file from backup..."
        cp "$BACKUP_FILE_PATH" "$LOGIN_FILE_PATH"
        echo "Original login file restored successfully."
    else
        echo "Backup file not found. Cannot restore the original login file."
        exit 1
    fi

fi
