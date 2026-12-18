<div align="center">

# 🖥️ Matrix Login: animated login themes for Unraid

**Swap Unraid's login screen for an animated theme.**
Install the plugin, pick a theme in Settings, done.

[![Themes](https://img.shields.io/badge/themes-7_available-blueviolet?style=flat-square)](#themes)
[![Unraid](https://img.shields.io/badge/Unraid-6.10%2B_%2F_7.x-orange?style=flat-square)](https://unraid.net)
[![Tests](https://github.com/ChonkyVibes/unraidMatrix/actions/workflows/test.yml/badge.svg)](https://github.com/ChonkyVibes/unraidMatrix/actions/workflows/test.yml)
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
| `arcade` | Retro arcade shooter | Pixel aliens marching down, a cannon picking them off, bunkers, a mystery saucer |

![The original seven themes](docs/themes.png)

---

## Install

1. In Unraid go to **Plugins → Install Plugin**
2. Paste this URL and press **Install**:
   ```
   https://raw.githubusercontent.com/ChonkyVibes/unraidMatrix/main/unraid.matrix.plg
   ```
3. Open **Settings → Utilities → Matrix Login**

On first install it switches on the Matrix theme straight away, using your server's name. It re-applies itself at every boot, and uninstalling the plugin puts Unraid's own login page back.

## Settings

- switch the themed login on or off
- pick a theme (it loads that theme's own colours), or **Random**: a new theme each boot, or each visit
- set the name, subtitle and colours (only the colours the chosen theme uses are shown), with **Reset colours**
- add an optional **login banner** line under the form (e.g. "Authorised access only")
- set **motion**: full, reduced (gentler animation, lighter on old tablets and phones), or automatic (reduced on devices set to reduce motion)
- watch a **live preview** right on the settings page as you change things, or open it full size
- **Restore stock login** in one click

## How it stays safe across Unraid updates

The plugin keeps the login logic (sessions, password checks, lockouts) from the Unraid version you're running and only swaps in the theme's page design, so login fixes in Unraid updates keep working with a theme on.

Each boot it keeps a fresh copy of the stock login page to restore from, checks the themed page with `php -l` before installing it, and leaves the login page alone if anything looks off (an error shows on the settings page).

Locked out anyway? Over SSH:

```bash
php /usr/local/emhttp/plugins/unraid.matrix/scripts/apply.php restore
```

---

## Theme details

Default colours are what **Reset colours** puts back.

### `matrix` — The original

Default colour: accent `#00ff41` (classic Matrix green)

- Falling katakana/ASCII rain with bright white head characters
- CRT scanline overlay and edge vignette
- Pulsing border on the login panel
- Terminal chrome header with dot indicators

### `space` — Deep space

Default colours: accent `#a78bfa` (soft purple), nebula `#7b2fff` and `#ff2f7b`

- Animated star field with twinkling and colour tints
- Random shooting stars streaking across the screen
- Dual-colour nebula glow behind everything
- Login panel gently floats up and down
- Orbiting planet icon above the server name

### `storm` — Thunderstorm

Default colours: accent `#7ab8d4` (rain blue-grey), lightning `#c8e8ff`

- 280 angled rain streaks with wind drift and bottom splash ripples
- Random branching lightning bolts striking every few seconds
- Occasional double-flash after a strike
- Full screen flash overlay during lightning
- Storm cloud + lightning bolt icon in the header

### `cyber` — Cyberpunk

Default colours: accent `#c724ff` (electric purple), glitch glow `#ff00aa`

- Animated hexagon grid covering the full background, pulsing and glowing
- Glitch effect on the server name — chromatic aberration slices
- Floating data particles drifting upward through the grid
- Horizontal scan line sweeping down the screen
- Live clock ticking in the status bar
- Randomised system ID that occasionally glitches a character
- Corner bracket chrome on the login panel
- Inputs labelled `ID://` and `KY://`

### `amber` — Amber CRT

Default colour: accent `#ffb000` (amber phosphor)

- A fake server log types itself out behind the login box: mounts, disk temps, mover runs, container starts
- Phosphor glow on every character, scanlines and an occasional screen flicker
- Rounded-corner CRT vignette
- Inverted amber header bar, `$` prompts, inputs that glow when focused

### `synthwave` — Synthwave

Default colours: accent `#ff3cac` (hot pink), grid `#29d3ff` (cyan)

- Big striped sunset sun glowing around a see-through glass login box
- Two layers of mountains with neon edges
- Perspective neon grid floor rolling towards you, under a twinkling starfield
- Chrome-gradient italic server name, pink-to-cyan login button

### `minimal` — Minimal

Default colour: accent `#6ea8fe` (soft blue)

- Soft colour glows drifting very slowly behind a frosted-glass login box
- Clean type, rounded inputs, solid accent button
- The calmest of the lot: good for a work-ish server

### `arcade` — Arcade attack

Default colours: accent `#39ff14` (arcade green), aliens `#f4f4f4` (white), saucer `#ff2d55` (red)

![Arcade attack](docs/arcade.png)

- A wave of pixel aliens marches side to side and steps down, speeding up as they thin out
- A cannon plays itself: picks a column, slides under it, fires; aliens drop zig-zag bombs back
- Bunkers that chip away, a mystery saucer for bonus points, live score, hi-score and wave count
- Chunky pixel login box, blinking INSERT COIN, a LOGIN button that presses in

---

## Development

```
unraidMatrix/
├── unraid.matrix.plg         # Plugin installer Unraid reads
├── src/usr/local/emhttp/plugins/unraid.matrix/
│   ├── MatrixLogin.page      # Settings page
│   ├── include/render.php    # Builds the themed page, keeps Unraid's login logic
│   ├── scripts/apply.php     # Apply / restore (runs at boot and on Apply)
│   ├── preview.php           # Live preview
│   └── themes/*_login.php    # The eight themes
├── archive/                  # Built plugin packages
├── build.sh                  # Builds a package and updates the .plg
├── plugins/, ca_profile.xml  # Community Apps listing
├── tests/                    # Test suite
└── docs/                     # Screenshots
```

**Releasing an update:** run `./build.sh` (version defaults to today's date; add a letter for a second release that day, e.g. `./build.sh 2026.12.13b`), add a `###<version>` entry to `<CHANGES>` in the .plg, and commit `archive/` and the .plg. Unraid picks up the update from the .plg on `main`.

**Adding a theme:** drop a `<name>_login.php` into `themes/` (copy an existing one: the login form and the PHP bits in it must stay), then add it to `UM_THEMES` and `UM_PALETTES` in `render.php`. Placeholders like `%%ACCENT_COLOR%%`, `%%ACCENT_RGB%%`, `%%SERVER_NAME%%` and `%%SUBTITLE_TEXT%%` are filled in from the settings.

**Tests:** `bash tests/run.sh` runs everything: the apply/restore scenarios against Unraid's current stock login page (fetched from [unraid/webgui](https://github.com/unraid/webgui)), and browser tests of every theme and the settings page. It needs `php`, and `python3` with `playwright` for the browser part (`--no-ui` skips it). GitHub Actions runs the suite on every push, checks the package in `archive/` matches the source and the `.plg`, and runs weekly against Unraid's latest login page to give early warning of Unraid changes.

---

## Notes

- Needs Unraid 6.10 or newer
- The themed page replaces `/usr/local/emhttp/webGui/include/.login.php`, which lives in RAM: the plugin re-applies it at every boot
- Server name, subtitle and banner accept any UTF-8 text except `"` and `\`
- Colours are full 6-digit hex (`#rrggbb`)

---

<div align="center">

Made for the Unraid community · PRs welcome

</div>
