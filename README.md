<div align="center">

# 🖥️ Unraid Custom Login Themes

**Drop-in animated login screen replacements for your Unraid server.**
Pick a theme, set your branding, run the script — done.

[![Themes](https://img.shields.io/badge/themes-4_available-blueviolet?style=flat-square)](#themes)
[![Unraid](https://img.shields.io/badge/Unraid-6.x_%2F_7.x-orange?style=flat-square)](https://unraid.net)
[![License](https://img.shields.io/badge/license-MIT-green?style=flat-square)](LICENSE)

</div>

---

## Themes

| Theme | Vibe | Key effect |
|-------|------|------------|
| `matrix` | Classic green terminal | Falling katakana rain, CRT scanlines |
| `space` | Deep space observatory | Twinkling stars, shooting stars, nebula glow |
| `storm` | Dark thunderstorm | Driving rain, branching lightning bolts, screen flash |
| `cyber` | Cyberpunk hex grid | Animated hex grid, glitch name effect, live clock |

---

## Quick start

### 1. Download the install script

Save [`matrix_login_install.sh`](./matrix_login_install.sh) to your Unraid server — the `/boot/` drive is a good spot so it survives reboots.

### 2. Edit the branding config

Open the script and fill in the block at the top — this is the **only part you need to touch**:

```bash
# ╔══════════════════════════════════════════════════════════╗
# ║              MATRIX LOGIN — BRANDING CONFIG              ║
# ║         Edit these variables before running              ║
# ╚══════════════════════════════════════════════════════════╝

THEME="matrix"                    # Options: matrix, space, storm, cyber

CUSTOM_SERVER_NAME="MyServer"     # Name shown on the login screen
CUSTOM_SUBTITLE="Access Terminal" # Typewriter text beneath the name
CUSTOM_ACCENT_COLOR="#00ff41"     # Main accent hex colour

# Space theme only
NEBULA_COLOR="#7b2fff"            # Primary nebula glow colour
NEBULA2_COLOR="#ff2f7b"           # Secondary nebula glow colour

# Storm theme only
LIGHTNING_COLOR="#c8e8ff"         # Lightning bolt colour

# Cyber theme only
GLOW_COLOR="#ff00ff"              # Secondary glitch/glow colour
```

> Theme-specific variables (nebula colours, lightning colour, glow colour) are ignored when you're not using that theme — no need to delete them.

### 3. Run the script

```bash
bash /boot/matrix_login_install.sh
```

The script will:
1. Back up your original login file to `.login_backup.php` (only on first run)
2. Clone this repo to a temp directory
3. Patch your branding into the theme file
4. Install it to the correct Unraid path
5. Clean up the temp directory

---

## Theme details

### `matrix` — The original

```bash
THEME="matrix"
CUSTOM_ACCENT_COLOR="#00ff41"     # Classic Matrix green
CUSTOM_SUBTITLE="Access Terminal"
```

- Falling katakana/ASCII rain with bright white head characters
- CRT scanline overlay and edge vignette
- Pulsing border on the login panel
- Terminal chrome header with dot indicators

---

### `space` — Deep space

```bash
THEME="space"
CUSTOM_ACCENT_COLOR="#a78bfa"     # Soft purple
NEBULA_COLOR="#7b2fff"            # Primary nebula (purple)
NEBULA2_COLOR="#ff2f7b"           # Secondary nebula (pink)
CUSTOM_SUBTITLE="Deep Space Access"
```

- Animated star field with twinkling and colour tints
- Random shooting stars streaking across the screen
- Dual-colour nebula glow behind everything
- Login panel gently floats up and down
- Orbiting planet icon above the server name

---

### `storm` — Thunderstorm

```bash
THEME="storm"
CUSTOM_ACCENT_COLOR="#7ab8d4"     # Rain blue-grey
LIGHTNING_COLOR="#c8e8ff"         # Icy white-blue lightning
CUSTOM_SUBTITLE="Storm Protocol Active"
```

- 280 angled rain streaks with wind drift and bottom splash ripples
- Random branching lightning bolts striking every few seconds
- Occasional double-flash after a strike
- Full screen flash overlay during lightning
- Storm cloud + lightning bolt icon in the header

---

### `cyber` — Cyberpunk

```bash
THEME="cyber"
CUSTOM_ACCENT_COLOR="#c724ff"     # Electric purple
GLOW_COLOR="#ff00aa"              # Hot pink glitch
CUSTOM_SUBTITLE="Neural Link Established"
```

- Animated hexagon grid covering the full background, pulsing and glowing
- Glitch effect on the server name — chromatic aberration slices
- Floating data particles drifting upward through the grid
- Horizontal scan line sweeping down the screen
- Live clock ticking in the status bar
- Randomised system ID that occasionally glitches a character
- Corner bracket chrome on the login panel
- Inputs labelled `ID://` and `KY://`

---

## Restoring the original login page

Set `INSTALL=false` at the top of the script and run it again:

```bash
# In matrix_login_install.sh, change:
INSTALL=true
# to:
INSTALL=false
```

```bash
bash /boot/matrix_login_install.sh
```

This restores from the backup taken on first install. The backup lives at:
```
/usr/local/emhttp/webGui/include/.login_backup.php
```

---

## Running on array start

The login file lives on Unraid's RAM disk and resets every reboot, so the script needs to run each time the array starts. The easiest way to do this is with the **User Scripts** plugin.

### Setup with User Scripts

1. Install the **User Scripts** plugin from the Unraid Community Apps store if you don't have it already
2. Go to **Settings → User Scripts**
3. Click **Add New Script** and give it a name (e.g. `Matrix Login Theme`)
4. Click the ⚙️ gear icon next to your new script and select **Edit Script**
5. Paste the full contents of `matrix_login_install.sh` into the editor — make sure to set your branding variables at the top first
6. Click **Save**
7. In the schedule dropdown next to the script, select **At Startup of Array**
8. Click **Apply**

The theme will now install itself automatically every time your array starts.

> The script is safe to run on every boot — it detects an existing backup and skips the backup step, so your original login file is always preserved.

---

## Adding your own theme

1. Create a new file named `yourtheme_login.php` following the same placeholder system:

| Placeholder | Replaced with |
|-------------|---------------|
| `%%SERVER_NAME%%` | Your custom server name |
| `%%SUBTITLE_TEXT%%` | Typewriter subtitle text |
| `%%ACCENT_COLOR%%` | Main accent hex (e.g. `#00ff41`) |
| `%%ACCENT_RGB%%` | Main accent as `R,G,B` (e.g. `0,255,65`) |
| `%%NEBULA_RGB%%` | Nebula colour as `R,G,B` |
| `%%NEBULA2_RGB%%` | Second nebula colour as `R,G,B` |
| `%%LIGHTNING_RGB%%` | Lightning colour as `R,G,B` |
| `%%GLOW_COLOR%%` | Glow hex colour |
| `%%GLOW_RGB%%` | Glow colour as `R,G,B` |

2. Push the file to this repo
3. Set `THEME="yourtheme"` in the install script

---

## File structure

```
unraidMatrix/
├── matrix_login.php          # Matrix rain theme
├── space_login.php           # Deep space theme
├── storm_login.php           # Thunderstorm theme
├── cyber_login.php           # Cyberpunk hex grid theme
├── matrix_login_install.sh   # Install / restore script
└── README.md
```

---

## Notes

- Tested on Unraid 6.12 and 7.x
- The login file is replaced at `/usr/local/emhttp/webGui/include/.login.php`
- Unraid stores this on the RAM disk — it resets on reboot, which is why running the script on array start is recommended
- Custom names accept any UTF-8 characters; avoid single quotes in the name as they can interfere with `sed`
- Accent colours must be full 6-digit hex (`#rrggbb`) — shorthand like `#0f4` is not supported

---

<div align="center">

Made for the Unraid community · PRs welcome

</div>
