<div align="center">

# 🖥️ Unraid Custom Login Themes

**Drop-in animated login screen replacements for your Unraid server.**
Install the plugin, pick a theme in Settings, done.

[![Themes](https://img.shields.io/badge/themes-7_available-blueviolet?style=flat-square)](#themes)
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
| `amber` | Old amber phosphor terminal | Server log typing out behind the box, scanlines, screen flicker |
| `synthwave` | Retro outrun sunset | Striped neon sun, mountains, grid floor rolling towards you |
| `minimal` | Clean and quiet | Soft colour glows drifting slowly, frosted-glass login box |

![All seven themes](docs/themes.png)

---

## Install the plugin (recommended)

1. In Unraid go to **Plugins → Install Plugin**
2. Paste this URL and press **Install**:
   ```
   https://raw.githubusercontent.com/ChonkyVibes/unraidMatrix/main/unraid.matrix.plg
   ```
3. Open **Settings → Utilities → Matrix Login**

On first install it switches on the Matrix theme straight away, using your server's name. From the settings page you can:

- switch the themed login on or off
- pick a theme (it loads that theme's own colours), or **Random**: a new theme each boot, or each visit
- set the name, subtitle and colours (only the colours the chosen theme uses are shown), with **Reset colours**
- add an optional **login banner** line under the form (e.g. "Authorised access only")
- upload a **logo** (shown above the name) and a **background image** (laid over the animation, with a strength slider)
- set **motion**: full, reduced (gentler animation, lighter on old tablets and phones), or automatic (reduced on devices set to reduce motion)
- watch a **live preview** right on the settings page as you change things, or open it full size
- **Restore stock login** in one click

It re-applies itself at every boot, so you don't need a User Script. Uninstalling the plugin puts Unraid's own login page back.

**How it stays safe across Unraid updates:** the plugin keeps the login logic (sessions, password checks, lockouts) from the Unraid version you're running, and only swaps in the theme's page design. So login fixes in Unraid updates keep working with a theme on. Each boot it keeps a fresh copy of the stock page to restore from, checks the result before installing it, and leaves the login page alone if anything looks off.

**Moving from the script?** Delete the User Script first (or set it to not run), then install the plugin. The plugin spots a page themed by the old script and replaces it cleanly.

---

## Script install (the old way)

Still works, if you'd rather not use the plugin.


### Edit the branding config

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

### `amber` — Amber CRT

```bash
THEME="amber"
CUSTOM_ACCENT_COLOR="#ffb000"     # Amber phosphor
CUSTOM_SUBTITLE="Access Terminal"
```

- A fake server log types itself out behind the login box: mounts, disk temps, mover runs, container starts
- Phosphor glow on every character, scanlines and an occasional screen flicker
- Rounded-corner CRT vignette
- Inverted amber header bar, `$` prompts, inputs that glow when focused

### `synthwave` — Synthwave

```bash
THEME="synthwave"
CUSTOM_ACCENT_COLOR="#ff3cac"     # Hot pink sun and border
GRID_COLOR="#29d3ff"              # Cyan grid floor
CUSTOM_SUBTITLE="Access Terminal"
```

- Big striped sunset sun glowing around a see-through glass login box
- Two layers of mountains with neon edges
- Perspective neon grid floor rolling towards you, under a twinkling starfield
- Chrome-gradient italic server name, pink-to-cyan login button

### `minimal` — Minimal

```bash
THEME="minimal"
CUSTOM_ACCENT_COLOR="#6ea8fe"     # Soft blue
CUSTOM_SUBTITLE="Access Terminal"
```

- Soft colour glows drifting very slowly behind a frosted-glass login box
- Clean type, rounded inputs, solid accent button
- The calmest of the lot: good for a work-ish server

---

## Restoring the original login page

Set `INSTALL=false` at the top of the script and run it again:

```bash
# In install.sh, change:
INSTALL=true
# to:
INSTALL=false
```

## Running on array start

The login file lives on Unraid's RAM disk and resets every reboot, so the script needs to run each time the array starts. The easiest way to do this is with the **User Scripts** plugin.

### Setup with User Scripts

1. Install the **User Scripts** plugin from the Unraid Community Apps store if you don't have it already
2. Go to **Settings → User Scripts**
3. Click **Add New Script** and give it a name (e.g. `Login Theme`)
4. Click the ⚙️ gear icon next to your new script and select **Edit Script**
5. Paste the full contents of `install.sh` into the editor — make sure to set your branding variables at the top first
6. Click **Save**
7. In the schedule dropdown next to the script, select **At Startup of Array**
8. Click **Apply**

The theme will now install itself automatically every time your array starts.

> The script is safe to run on every boot — it detects an existing backup and skips the backup step, so your original login file is always preserved.

---

## File structure

```
unraidMatrix/
├── matrix_login.php          # Matrix rain theme
├── space_login.php           # Deep space theme
├── storm_login.php           # Thunderstorm theme
├── cyber_login.php           # Cyberpunk hex grid theme
├── amber_login.php           # Amber CRT theme
├── synthwave_login.php       # Synthwave theme
├── minimal_login.php         # Minimal theme
├── install.sh                # Script install / restore (the old way)
├── unraid.matrix.plg         # Plugin installer
├── src/                      # Plugin files (settings page, apply script, preview)
├── archive/                  # Built plugin packages
├── build.sh                  # Builds a package and updates the .plg
├── tests/                    # Test suite (apply/restore scenarios + browser tests)
└── README.md
```

To release a plugin update: run `./build.sh` (version defaults to today's date), add a `###<version>` entry to `<CHANGES>` in the .plg, and commit `archive/` and the .plg. Unraid picks up the update from the .plg on `main`.

### Tests

`bash tests/run.sh` runs everything: the apply/restore scenarios against Unraid's current stock login page (fetched from [unraid/webgui](https://github.com/unraid/webgui)), and browser tests of every theme and the settings page. It needs `php`, and `python3` with `playwright` for the browser part (`--no-ui` skips it).

GitHub Actions runs the suite on every push, checks the package in `archive/` matches the source and the `.plg`, and runs weekly against Unraid's latest login page to give early warning of Unraid changes.

---

## Notes

- Tested on Unraid 6.12 and 7.x
- The login file is replaced at `/usr/local/emhttp/webGui/include/.login.php`
- Unraid stores this on the RAM disk — it resets on reboot, which is why running the script on array start is recommended
- Custom names accept any UTF-8 characters. With the script, avoid single quotes in the name as they can interfere with `sed` (the plugin has no such limit, apart from `"` and `\\`)
- Accent colours must be full 6-digit hex (`#rrggbb`) — shorthand like `#0f4` is not supported

---

<div align="center">

Made for the Unraid community · PRs welcome

</div>
