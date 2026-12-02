"""Responsive/visual checks with an isolated Chrome profile and synthetic fixtures."""
import json
import html
from pathlib import Path
import re
import sys

ROOT = Path(__file__).resolve().parents[2]
OUT = ROOT / "storage/registration-test"
sys.path.insert(0, str(OUT / "python-deps"))
from playwright.sync_api import sync_playwright
import http_test as fixtures

COUNT = 0


def check(ok, label):
    global COUNT
    if not ok:
        raise AssertionError(label)
    COUNT += 1
    print("PASS", label, flush=True)


def no_overflow(page, label):
    check(page.evaluate("document.documentElement.scrollWidth <= window.innerWidth + 1"), label + ": nessuno scorrimento orizzontale")


def run():
    result = json.loads((OUT / "http-result.json").read_text())
    fixtures.sql("UPDATE squadre SET logo_url=? WHERE id=?", fixtures.BASE + "/assets/brand/01_loghi/png/logo_scudetto_compatto.png", fixtures.FIXTURE["team"])
    existing=fixtures.sql("SELECT corpo FROM iscrizioni_outbox WHERE destinatario='person95@example.invalid' AND oggetto='Invito iscrizione giocatore' ORDER BY id DESC LIMIT 1")
    if existing:
        invitation={"ok":True,"result":{"url":html.unescape(re.search(r'href="([^"]*giocatore.php\?token=[^"]+)"',existing[0]['corpo'])[1])}}
    else:
        invitation = fixtures.fx("invite", team=int(fixtures.scalar("SELECT id FROM squadre WHERE id_capitano=(SELECT id FROM capitani WHERE email='person21@example.invalid')")), captain=int(fixtures.scalar("SELECT id FROM capitani WHERE email='person21@example.invalid'")), input=fixtures.person(95))
    check(invitation["ok"], "Fixture invito dedicata al browser")
    errors = []
    with sync_playwright() as driver:
        browser = driver.chromium.launch(executable_path="C:/Program Files/Google/Chrome/Application/chrome.exe", headless=True)
        context = browser.new_context(viewport={"width": 1440, "height": 1100})
        context.route("**/*", lambda route: route.continue_() if route.request.url.startswith(fixtures.BASE) or route.request.url.startswith("blob:") else route.abort())
        page = context.new_page()
        page.on("pageerror", lambda e: errors.append(str(e)))
        page.goto(fixtures.BASE + "/capitano/login.php")
        page.locator("#email").fill("person1@example.invalid")
        page.locator("#password").fill(fixtures.FIXTURE["password"])
        page.get_by_role("button", name="Mostra password").click()
        check(page.locator("#password").get_attribute("type") == "text", "Mostra password nel browser")
        page.get_by_role("button", name="Nascondi password").click()
        check(page.locator("#password").get_attribute("type") == "password", "Nascondi password nel browser")
        page.get_by_role("button", name="Accedi", exact=True).click()
        page.wait_for_url("**/capitano/dashboard.php")
        for width, label in [(1440, "desktop"), (768, "tablet"), (390, "telefono")]:
            page.set_viewport_size({"width": width, "height": 1100})
            page.goto(fixtures.BASE + "/capitano/dashboard.php")
            no_overflow(page, "Dashboard " + label)
            form = page.locator(".team-settings-form")
            color = form.locator('input[type="color"]').bounding_box()
            checkbox = form.locator('input[name="remove_logo"]').bounding_box()
            check(color["width"] <= 100 and checkbox["width"] <= 24 and checkbox["height"] <= 24, "Colore e checkbox compatti " + label)
            save = form.get_by_role("button", name="Salva logo e colore").bounding_box()
            manage = form.get_by_role("link", name="Gestisci numeri di maglia").bounding_box()
            check(manage["y"] >= save["y"] + save["height"] if width == 390 else abs(manage["y"] - save["y"]) < 2, "Azioni squadra allineate " + label)
            form.screenshot(path=str(OUT / ("team-form-" + label + ".png")))
            page.goto(fixtures.BASE + "/capitano/giocatori.php")
            no_overflow(page, "Giocatori " + label)
            boxes = [page.locator('.player-add-form [name="' + name + '"]').bounding_box() for name in ["nome", "cognome", "email"]]
            check(boxes[0]["y"] < boxes[1]["y"] < boxes[2]["y"] if width == 390 else max(b["y"] for b in boxes) - min(b["y"] for b in boxes) < 2, "Campi giocatore disposti correttamente " + label)
            page.locator(".player-add-form").screenshot(path=str(OUT / ("player-form-" + label + ".png")))
            page.goto(fixtures.BASE + "/capitano/profilo-giocatore.php")
            no_overflow(page, "Profilo capitano " + label)
            check(page.locator('#person-codice_fiscale').is_visible(), "CF disponibile nel profilo " + label)
        page.set_viewport_size({"width": 390, "height": 900})
        page.goto(invitation["result"]["url"].replace("http://torneobaone.test", fixtures.BASE))
        page.locator('#person-data_nascita').fill("2009-12-01")
        page.locator('#person-data_nascita').dispatch_event("change")
        check(page.locator('#minor-paper-note').is_visible() and not page.locator('#adult-consents').is_visible(), "Minore: istruzioni cartacee visibili e consensi adulti nascosti")
        check(all(field.is_disabled() for field in page.locator('#adult-consents input').all()), "Consensi adulti non obbligatori nel form minorenne")
        no_overflow(page, "Modulo minorenne telefono")
        page.screenshot(path=str(OUT / "minor-form-phone.png"), full_page=True)
        page.goto(fixtures.BASE + "/iscrizione/stato.php?token=" + result["management_token"])
        no_overflow(page, "Riepilogo partecipante telefono")
        page.screenshot(path=str(OUT / "registration-status-phone.png"), full_page=True)
        for width, label in [(1440, "desktop"), (390, "telefono")]:
            page.set_viewport_size({"width": width, "height": 1000})
            page.goto(fixtures.BASE + "/capitano/registrati.php")
            no_overflow(page, "Signup " + label)
        page.goto(fixtures.BASE + "/admin/login.php")
        page.locator('#username').fill("registration_admin")
        page.locator('#password').fill(fixtures.FIXTURE["password"])
        page.get_by_role("button", name="Accedi", exact=True).click()
        page.wait_for_url(re.compile(r"/(?:staff|admin)/(?:index\.php)?$"))
        for width, label in [(1440, "desktop"), (390, "telefono")]:
            page.set_viewport_size({"width": width, "height": 1100})
            page.goto(fixtures.BASE + "/admin/iscrizioni/configurazione.php")
            no_overflow(page, "Configurazione staff " + label)
            page.screenshot(path=str(OUT / ("admin-config-" + label + ".png")), full_page=True)
            page.goto(fixtures.BASE + "/admin/iscrizioni/partecipante.php?id=" + str(result["minor_id"]))
            no_overflow(page, "Verifica staff " + label)
        check(not errors, "Nessuna eccezione JavaScript: " + str(errors))
        browser.close()
    (OUT / "browser-result.json").write_text(json.dumps({"checks": COUNT, "javascript_errors": errors}, indent=2))
    print(f"SUCCESS: {COUNT} verifiche browser, viewport 1440/768/390.")


if __name__ == "__main__":
    run()
