"""Browser tests: every theme renders cleanly, reduced motion works, and the settings page
works end to end (theme colours, reset, random, live preview, uploads, Apply, Restore).

Needs: tests/setup-root.sh --serve already running (UM_ROOT, UM_PORT), and playwright.
Run:   python3 tests/test_ui.py [--shots DIR]
"""
import json, os, subprocess, sys, tempfile
from urllib.parse import urlencode
from playwright.sync_api import sync_playwright

ROOT = os.environ["UM_ROOT"]
URL = f"http://127.0.0.1:{os.environ.get('UM_PORT', '8899')}"
TESTS = os.path.dirname(os.path.abspath(__file__))
SHOTS = sys.argv[sys.argv.index("--shots") + 1] if "--shots" in sys.argv else None
LOGIN = f"{ROOT}/usr/local/emhttp/webGui/include/.login.php"
CFGDIR = f"{ROOT}/boot/config/plugins/unraid.matrix"
THEMES = ["matrix", "space", "storm", "cyber", "amber", "synthwave", "minimal"]
PALETTES = json.loads(subprocess.check_output(["php", "-r",
    f"require '{ROOT}/usr/local/emhttp/plugins/unraid.matrix/include/render.php'; echo json_encode(UM_PALETTES);"]))
results = []


def check(name, cond):
    results.append((bool(cond), name))
    print(("PASS " if cond else "FAIL ") + name, flush=True)


def page_errors(page):
    errs = []
    page.on("pageerror", lambda e: errs.append(str(e)))
    return errs


def fps(page):
    return page.evaluate("""() => new Promise(done => {
        let n = 0; const start = performance.now();
        (function tick() { n++; if (performance.now() - start < 2000) requestAnimationFrame(tick); else done(n / 2); })();
    })""")


with sync_playwright() as p:
    browser = p.chromium.launch()

    # --- every theme renders, in its own colours
    page = browser.new_page(viewport={"width": 1280, "height": 800})
    for t in THEMES:
        errs = page_errors(page)
        q = {"THEME": t, "SERVER_NAME": "chonkyvibes", "SUBTITLE": "Access Terminal", "MOTION": "full", **PALETTES[t]}
        page.goto(f"{URL}/plugins/unraid.matrix/preview.php?{urlencode(q)}")
        page.wait_for_timeout(2600)
        typed = page.text_content("#subtitle") or ""
        check(f"{t}: renders, form present, subtitle types, no JS errors",
              page.locator("input[name=username]").count() == 1 and page.locator("input[name=password]").count() == 1
              and typed.startswith("Access") and not errs)
        if SHOTS:
            page.screenshot(path=f"{SHOTS}/theme_{t}.png")
    page.close()

    # --- reduced motion: ~8fps instead of 60, looping CSS effects paused
    page = browser.new_page()
    page.goto(f"{URL}/plugins/unraid.matrix/preview.php?THEME=matrix&MOTION=full")
    full = fps(page)
    page.goto(f"{URL}/plugins/unraid.matrix/preview.php?THEME=matrix&MOTION=reduced")
    reduced = fps(page)
    check(f"reduced motion slows animation ({full:.0f} -> {reduced:.0f} fps)", reduced <= 12 and full > 25)
    check("reduced motion pauses CSS effects", page.evaluate("document.documentElement.classList.contains('um-reduced')"))
    page.close()
    page = browser.new_page()
    page.emulate_media(reduced_motion="reduce")
    page.goto(f"{URL}/plugins/unraid.matrix/preview.php?THEME=matrix&MOTION=auto")
    check("automatic follows the device setting", page.evaluate("document.documentElement.classList.contains('um-reduced')"))
    page.close()

    # --- settings page, end to end
    page = browser.new_page(viewport={"width": 1200, "height": 1900})
    errs = page_errors(page)
    rows = lambda: page.eval_on_selector_all(".um-opt", "els => els.filter(e => e.style.display !== 'none').map(e => e.dataset.themes)")
    page.goto(f"{URL}/harness/settings.php")
    page.wait_for_timeout(1200)
    check("settings: matrix shows accent + reset only", rows() == ["all", "all"])
    page.select_option("select[name=THEME]", "amber")
    check("settings: picking amber loads its colour", page.input_value("input[name=ACCENT_COLOR]") == "#ffb000")
    page.select_option("select[name=THEME]", "synthwave")
    check("settings: synthwave shows its grid colour", "synthwave" in rows()
          and page.input_value("input[name=GRID_COLOR]") == "#29d3ff")
    page.fill("input[name=ACCENT_COLOR]", "#123456")
    page.click("input[value='Reset colours']")
    check("settings: reset colours", page.input_value("input[name=ACCENT_COLOR]") == "#ff3cac")
    page.select_option("select[name=THEME]", "random-load")
    check("settings: random hides colours", rows() == [])
    page.select_option("select[name=THEME]", "synthwave")
    page.fill("input[name=BANNER]", "Authorised access only <b>x</b>")
    page.wait_for_timeout(1800)
    frame = page.frame_locator("#um-preview")
    check("settings: live preview updates (banner escaped)",
          frame.locator(".um-banner").inner_text() == "Authorised access only <b>x</b>")

    big = os.path.join(tempfile.mkdtemp(), "big.png")
    with open(big, "wb") as f:
        f.write(open(f"{TESTS}/fixtures/logo.png", "rb").read() + os.urandom(600 * 1024))
    page.set_input_files("#um-file-logo", big)
    page.wait_for_timeout(800)
    check("settings: oversized logo refused", (page.evaluate("window.lastSwal && window.lastSwal.text") or "").startswith("Too big"))
    page.set_input_files("#um-file-logo", f"{TESTS}/fixtures/logo.png")
    page.wait_for_timeout(800)
    page.set_input_files("#um-file-background", f"{TESTS}/fixtures/logo.png")
    page.wait_for_timeout(1800)
    check("settings: uploads stored", os.path.exists(f"{CFGDIR}/logo.png") and os.path.exists(f"{CFGDIR}/background.png"))
    check("settings: thumbnail shown", "image.php?kind=logo" in (page.get_attribute("#um-thumb-logo", "style") or ""))
    check("settings: preview shows logo + background", frame.locator(".um-logo").count() == 1 and frame.locator(".um-bg").count() == 1)
    if SHOTS:
        page.screenshot(path=f"{SHOTS}/settings.png", full_page=True)

    page.click("input[type=submit][value=Apply]")
    page.wait_for_timeout(2500)
    login = open(LOGIN).read()
    check("settings: Apply puts synthwave live", "theme=synthwave " in login)
    check("settings: Apply includes banner, logo, background",
          "Authorised access only &lt;b&gt;x&lt;/b&gt;" in login and 'class="um-logo"' in login and "um-bg" in login)
    page.goto(f"{URL}/harness/settings.php")
    page.wait_for_timeout(800)
    check("settings: status shows the live theme", "Synthwave theme is live" in page.inner_text("body"))
    check("settings: logo present before remove", os.path.exists(f"{CFGDIR}/logo.png"))
    page.click("#um-remove-logo")
    page.wait_for_timeout(600)
    check("settings: remove logo", not os.path.exists(f"{CFGDIR}/logo.png"))
    page.click("input[value='Restore stock login']")
    page.wait_for_timeout(2500)
    check("settings: Restore puts the stock page back", "unraid.matrix theme=" not in open(LOGIN).read())
    check("settings: no JS errors", not errs)
    browser.close()

failed = [n for ok, n in results if not ok]
print(f"\ntest_ui: {'all passed' if not failed else str(len(failed)) + ' failed'}")
sys.exit(1 if failed else 0)
