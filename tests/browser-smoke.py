"""Optional end-to-end test with Playwright Chromium and the PHP upload harness."""

import base64
import io
import json
import os
from pathlib import Path
import socket
import subprocess
import time
import zipfile

from playwright.sync_api import expect, sync_playwright


ROOT = Path(__file__).resolve().parents[1]
CASES = json.loads((ROOT / "tests/fixtures/aps-reference.json").read_text())["cases"]
MIDI = base64.b64decode(next(case["input_base64"] for case in CASES if case["method"] == "midi_to_eseq"))


def file(name, data):
    return {"name": name, "mimeType": "application/octet-stream", "buffer": data}


def render():
    markup = subprocess.check_output([
        "php", "-r", 'ob_start(); require "tests/test-wordpress-integration.php"; ob_end_clean(); echo $html;'
    ], cwd=ROOT).decode()
    markup = markup.replace(r"https:\/\/example.com\/wp-admin\/admin-post.php", "/tests/http-harness.php")
    files = ["disklav-package", "disk-images", "performance", "review", "converter"]
    return ('<!doctype html><meta charset="UTF-8"><link rel="stylesheet" href="/assets/css/converter.css">'
            '<style>body{max-width:850px;margin:12px auto}</style>' + markup +
            ''.join(f'<script src="/assets/js/{name}.js"></script>' for name in files))


def check_performances(page):
    """Run the browser's comparison on each real PHP result and its APS input."""
    output = subprocess.check_output(["php", "-r", """
        require "includes/class-aps-emc-converter.php";
        foreach (json_decode(file_get_contents("tests/fixtures/aps-reference.json"), true)["cases"] as $case) {
            $input = base64_decode($case["input_base64"]);
            $song = APS_EMC_Converter::{$case["method"]}($input, ...$case["args"]);
            echo base64_encode($song), PHP_EOL;
        }
    """], cwd=ROOT).decode().splitlines()
    assert len(output) == len(CASES)
    results = page.evaluate("""pairs => {
        const api = window.APS_EMC_Performance;
        const read = text => api.analyze(Uint8Array.from(atob(text), c => c.charCodeAt(0)));
        return pairs.map(([original, converted]) => api.compare(read(original), read(converted)));
    }""", [[case["input_base64"], converted] for case, converted in zip(CASES, output)])
    for case, comparison in zip(CASES, results):
        assert "firstDifference" not in comparison, case["name"]
        if case["method"] == "eseq_to_midi":
            assert comparison["maxShiftMs"] == 0, case["name"]


def exercise(page, origin):
    errors = []
    uploads = []
    page.set_default_timeout(7000)
    page.on("pageerror", lambda error: errors.append(str(error)))
    page.on("dialog", lambda dialog: dialog.accept())
    page.route(origin + "/", lambda route: route.fulfill(content_type="text/html", body=render()))

    def upload(route):
        uploads.append(time.monotonic())
        if len(uploads) == 1:
            response = route.fetch(headers={"Origin": origin, "X-APS-Test-Rate-Limit": "1"})
            assert response.status == 429 and response.headers["retry-after"] == "1", (response.status, response.headers)
            route.fulfill(response=response)
        else:
            route.continue_()

    page.route("**/tests/http-harness.php", upload)
    page.goto(origin)
    check_performances(page)
    locate = page.locator
    choose = locate("[data-file-input]")
    convert = locate("[data-convert]")
    export = locate("[data-export]")

    last_download = 0

    def download(selector="[data-download-all]"):
        nonlocal last_download
        # Space out the twelve independent clicks to avoid Chromium's burst limit.
        time.sleep(max(0, last_download + 0.15 - time.monotonic()))
        with page.expect_download() as saving:
            locate(selector).first.click()
        last_download = time.monotonic()
        data = saving.value
        return data.suggested_filename, data.path().read_bytes()

    def screenshot(name):
        if os.environ.get("APS_EMC_SCREENSHOTS"):
            page.screenshot(path=Path(os.environ["APS_EMC_SCREENSHOTS"]) / (name + ".png"), full_page=True)

    screenshot("converter-interface")
    locate('[data-direction="midi-to-eseq"]').click()
    choose.set_input_files(file("First.mid", MIDI))
    locate(".aps-emc__review button").first.click()
    expect(locate(".aps-emc__comparison")).to_be_visible()
    convert.click()
    expect(locate("[data-wait]")).to_be_visible()
    expect(locate("[data-disks]")).to_be_visible()
    assert len(uploads) == 2 and uploads[1] - uploads[0] >= 0.98
    expect(locate(".aps-emc__comparison thead th")).to_have_count(3)
    expect(locate(".aps-emc__result")).to_contain_text("Pitches, velocities and channels match")
    screenshot("review")
    locate(".aps-emc__transport button").first.click()
    expect(locate(".aps-emc__transport button").first).to_have_text("Pause")
    locate(".aps-emc__sources button").first.click()
    locate(".aps-emc__transport button").last.click()
    locate(".aps-emc__review button").first.click()

    title = locate(".aps-emc__song-title input").first
    # WordPress themes commonly set a dark fill on all hovered or focused buttons.
    theme = page.add_style_tag(content="""
        button[type="button"]:is(:hover, :focus, :active) {
            background: #404040; color: white; box-shadow: inset 0 0 0 2px #404040;
        }
    """)
    preview = locate(".aps-emc__review .aps-emc__text-button").first
    for control in (preview, locate("[data-clear]")):
        control.hover()
        expect(control).to_have_css("background-color", "rgba(0, 0, 0, 0)")
        expect(control).to_have_css("color", "rgb(20, 69, 219)")
        expect(control).to_have_css("box-shadow", "none")
    title.focus()
    page.keyboard.press("Tab")
    expect(preview).to_be_focused()
    expect(preview).to_have_css("background-color", "rgba(0, 0, 0, 0)")
    expect(preview).to_have_css("outline-style", "solid")
    theme.evaluate("style => style.remove()")
    title.fill("♪")
    assert locate("[data-download-all]").is_disabled()
    title.fill("Café")
    locate("[data-disk-title]").fill("Sunday recital")
    expect(locate("[data-screen-song]")).to_contain_text("Café")
    _, original = download('[data-item-action="download"]')
    assert original[0x57:0x77] == b"Caf\xe9".ljust(32)
    _, archive = download()
    with zipfile.ZipFile(io.BytesIO(archive)) as songs:
        assert songs.namelist() == ["PIANODIR.FIL", "FIRST.FIL"]
        catalog = songs.read("PIANODIR.FIL")
        song = songs.read("FIRST.FIL")
        assert catalog[0x10:0x60] == song[0x27:0x77]
    export.select_option("img")
    screenshot("download")
    filename, img = download()
    assert filename.endswith(".img") and len(img) == 737280
    assert img[14 * 512:14 * 512 + 6144] == catalog and song in img
    export.select_option("hfe")
    filename, hfe = download()
    assert filename.endswith(".hfe") and hfe[:8] == b"HXCPICFE"

    locate('[data-direction="rebuild"]').click()
    damaged = bytearray(catalog)
    damaged[:16] = bytes(16)
    damaged[0x40:0x60] = b"Recovered".ljust(32)
    damaged[0x1310:0x1318] = bytes(8)
    choose.set_input_files([file("second.FIL", song), file("first.FIL", song), file("PIANODIR.FIL", bytes(damaged))])
    convert.click()
    expect(title).to_have_value("Recovered")
    expect(locate("[data-screen-name]")).to_have_text("FIRST.FIL")
    locate("[data-next]").click()
    expect(locate("[data-screen-name]")).to_have_text("SECOND.FIL")
    export.select_option("index")
    filename, rebuilt = download()
    assert filename == "PIANODIR.FIL" and rebuilt[0:16] == catalog[0:16]
    assert rebuilt[0x1316] == 3 and rebuilt[0x40:0x60] == b"Recovered".ljust(32)
    assert download('[data-item-action="download"]')[1] == song
    locate('[data-item-action="move-down"]').first.click()
    assert download()[1][0x10:0x1B] == b"SECOND  FIL"
    page.set_viewport_size({"width": 360, "height": 760})
    screenshot("repair-mobile")
    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth")
    locate("[data-clear]").click()
    choose.set_input_files([file(f"Song{i}.FIL", song) for i in range(61)])
    convert.click()
    expect(locate("[data-disk-number] option")).to_have_count(2)
    _, archive = download()
    with zipfile.ZipFile(io.BytesIO(archive)) as songs:
        assert len(songs.namelist()) == 63
        assert songs.read("Disk-01/PIANODIR.FIL")[0x1316] == 61
        assert songs.read("Disk-02/PIANODIR.FIL")[0x1316] == 2
    export.select_option("img")
    _, archive = download()
    with zipfile.ZipFile(io.BytesIO(archive)) as images:
        assert images.namelist() == ["Disk-01.img", "Disk-02.img"]
        assert all(len(images.read(name)) == 737280 for name in images.namelist())
    assert len(uploads) == 2, "Repair and preview must stay local"

    locate('[data-direction="eseq-to-midi"]').click()
    choose.set_input_files(file("First.FIL", song))
    convert.click()
    expect(title).to_have_value("Café")
    title.fill("Encore")
    _, result = download('[data-item-action="download"]')
    assert result[:4] == b"MThd" and b"\xff\x03\x06Encore" in result
    with zipfile.ZipFile(io.BytesIO(download()[1])) as songs:
        assert songs.read("First.mid") == result
    locate('[data-direction="midi-to-eseq"]').click()
    locate("[data-options] summary").click()
    locate('[value="mda"]').check()
    choose.set_input_files(file("CVP.mid", MIDI))
    convert.click()
    expect(locate('[data-state="ready"]')).to_be_visible()
    expect(locate("[data-disks]")).to_be_hidden()
    expect(locate(".aps-emc__song-title input")).to_have_count(0)
    _, mda = download('[data-item-action="download"]')
    assert mda[0x57:0x59] == b"\xf1\x00"
    locate('[data-direction="rebuild"]').click()
    choose.set_input_files([file("CVP.FIL", mda), file("bad.FIL", b"invalid")])
    convert.click()
    expect(locate('[data-state="failed"]')).to_have_count(2)
    expect(locate("[data-download-all]")).to_be_hidden()
    locate("[data-clear]").click()
    choose.set_input_files([file("Large.FIL", song.ljust(708 * 1024, b"\xf6")), file("Small.FIL", song)])
    convert.click()
    expect(locate("[data-disk-info]")).to_contain_text("Large.FIL")
    expect(locate("[data-download-all]")).to_be_hidden()
    locate('[data-item-action="remove"]').first.click()
    expect(locate("[data-download-all]")).to_be_visible()
    assert not errors, errors


def main():
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        address = "127.0.0.1:%d" % sock.getsockname()[1]
    with subprocess.Popen(["php", "-S", address], cwd=ROOT, stderr=subprocess.DEVNULL) as server:
        try:
            with sync_playwright() as playwright:
                browser = playwright.chromium.launch()
                exercise(browser.new_page(viewport={"width": 940, "height": 740}), "http://" + address)
                browser.close()
        finally:
            server.terminate()
    print("Browser smoke test passed.")


if __name__ == "__main__":
    main()
