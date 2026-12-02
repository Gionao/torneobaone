"""Isolated HTTP/SMTP/concurrency regression tests. Start tests/registration/router.php first."""
import concurrent.futures
import email.policy
import html
import http.cookiejar
import json
import os
from pathlib import Path
import re
import socketserver
import subprocess
import threading
import urllib.error
import urllib.parse
import urllib.request
from email.parser import BytesParser

ROOT = Path(__file__).resolve().parents[2]
OUT = ROOT / "storage/registration-test"
FIXTURE = json.loads((OUT / "fixture.json").read_text())
PHP = os.environ.get("TB_TEST_PHP", "C:/laragon/bin/php/php-8.5.11-Win32-vs17-x64/php.exe")
BASE = "http://127.0.0.1:18765"
ENV = dict(os.environ, DB_HOST="127.0.0.1;port=13307", DB_NAME=FIXTURE["database"], SITE_URL=BASE)
CHECKS = 0
MESSAGES = []
SMTP_FAIL = False


def check(ok, label):
    global CHECKS
    if not ok:
        raise AssertionError(label)
    CHECKS += 1
    print("PASS", label, flush=True)


def fx(action, **kwargs):
    process = subprocess.run([PHP, str(ROOT / "tests/registration/http_fixture.php")], input=json.dumps(dict(action=action, **kwargs)), text=True, capture_output=True, env=ENV, cwd=ROOT, timeout=30)
    if process.returncode:
        raise RuntimeError(process.stdout + process.stderr)
    return json.loads(process.stdout)


def sql(query, *params):
    response = fx("sql", sql=query, params=params)
    assert response["ok"], response
    return response["result"]


def scalar(query, *params):
    return next(iter(sql(query, *params)[0].values()))


def person(n):
    return fx("person", n=n)["result"]


class SMTP(socketserver.StreamRequestHandler):
    def handle(self):
        self.wfile.write(b"220 localhost test SMTP\r\n")
        while raw := self.rfile.readline():
            line = raw.decode("ascii", "replace").strip()
            verb = line.split(" ", 1)[0].upper()
            if verb in ("EHLO", "HELO"):
                self.wfile.write(b"250-localhost\r\n250 SIZE 20000000\r\n")
            elif verb == "RCPT":
                self.wfile.write(b"250 OK\r\n" if "@example.invalid" in line.lower() else b"550 Test recipients only\r\n")
            elif verb == "DATA":
                self.wfile.write(b"354 Send message\r\n")
                chunks = []
                while (data := self.rfile.readline()) not in (b".\r\n", b""):
                    chunks.append(data[1:] if data.startswith(b"..") else data)
                if SMTP_FAIL:
                    self.wfile.write(b"451 Simulated temporary failure\r\n")
                else:
                    MESSAGES.append(BytesParser(policy=email.policy.default).parsebytes(b"".join(chunks)))
                    self.wfile.write(b"250 Captured locally\r\n")
            elif verb == "QUIT":
                self.wfile.write(b"221 Bye\r\n")
                return
            else:
                self.wfile.write(b"250 OK\r\n")


class MailServer(socketserver.ThreadingTCPServer):
    allow_reuse_address = True


class Client:
    def __init__(self):
        self.cookies = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.cookies))

    def request(self, path, data=None, origin=BASE):
        request = urllib.request.Request(BASE + path, data=urllib.parse.urlencode(data).encode() if data is not None else None, headers={"Origin": origin, "Referer": BASE + path} if data is not None else {})
        try:
            response = self.opener.open(request, timeout=30)
        except urllib.error.HTTPError as error:
            response = error
        body = response.read()
        check(b"Fatal error" not in body and b"SQLSTATE" not in body and b"<b>Warning</b>" not in body, "HTTP senza errori PHP: " + path.split("?")[0])
        return response.status, body, response.headers, response.url

    def csrf(self, path):
        _, body, _, _ = self.request(path)
        match = re.search(rb'name="csrf_token"\s+value="([^"]+)"', body)
        if not match:
            raise AssertionError("CSRF non trovato: " + path)
        return html.unescape(match[1].decode())


def email_token(address, subject):
    body = scalar("SELECT corpo FROM iscrizioni_outbox WHERE destinatario=? AND oggetto=? ORDER BY id DESC LIMIT 1", address, subject)
    return re.search(r"token=([a-f0-9]{64})", body)[1]


def staff_login(role):
    client = Client()
    _, body, _, url = client.request("/admin/login.php", dict(username="registration_" + role, password=FIXTURE["password"]))
    check("login" not in url and b"Credenziali non valide" not in body, "Login staff " + role)
    return client


def captain_login(address):
    client = Client()
    _, body, _, url = client.request("/capitano/login.php", dict(email=address, password=FIXTURE["password"]))
    check("dashboard" in url and b"Credenziali non valide" not in body, "Login capitano " + address)
    return client


def run():
    global SMTP_FAIL
    check(re.fullmatch(r"tb_registration_[a-f0-9]+", FIXTURE["database"]) is not None, "Database HTTP isolato")
    sql("UPDATE capitani SET email_verificata_at=NOW() WHERE id<>?", FIXTURE["capitano"])
    sql("UPDATE giocatori SET email_verificata_at=NOW() WHERE id_capitano_account IS NOT NULL")
    sql("UPDATE tornei SET iscrizioni_chiuse=0,max_squadre=3,scadenza_iscrizioni='2998-01-01 12:00:00',data_inizio='2999-01-01'")
    anonymous = Client()
    for path in ["/admin/iscrizioni/configurazione.php", "/admin/iscrizioni/email.php", "/admin/iscrizioni/partecipante.php?id=1"]:
        _, _, _, url = anonymous.request(path)
        check("login" in url, "Endpoint staff richiede autenticazione: " + path)
    for path in ["/storage/registration-test/fixture.json", "/includes/registration_actions.php", "/tests/registration/http_fixture.php"]:
        status, _, _, _ = anonymous.request(path)
        check(status == 403, "Accesso file interno negato: " + path)
    admin, secretary, bar = staff_login("admin"), staff_login("segreteria"), staff_login("bar")
    check(secretary.request("/admin/iscrizioni/index.php")[0] == 200, "Segreteria accede alle iscrizioni")
    check(secretary.request("/admin/iscrizioni/configurazione.php")[0] == 403, "Segreteria esclusa dalla configurazione")
    for path in ["/admin/iscrizioni/index.php", "/admin/iscrizioni/configurazione.php", "/admin/iscrizioni/email.php", "/admin/iscrizioni/partecipante.php?id=1"]:
        check(bar.request(path)[0] == 403, "Ruolo POS escluso: " + path)
    previous_max = scalar("SELECT max_squadre FROM tornei LIMIT 1")
    admin.request("/admin/iscrizioni/configurazione.php", dict(action="save", max_squadre=999))
    check(scalar("SELECT max_squadre FROM tornei LIMIT 1") == previous_max, "POST configurazione senza CSRF non modifica dati")
    # Real signup/verification HTTP path, with local-only SMTP capture.
    p = person(31)
    signup = dict(p, nome_squadra="Squadra HTTP", colore_squadra="#174a7e", numero_giocatori_previsto="9", password=FIXTURE["password"])
    signup["csrf_token"] = anonymous.csrf("/capitano/registrati.php")
    count_before = int(scalar("SELECT COUNT(*) FROM squadre"))
    _, body, _, _ = anonymous.request("/capitano/registrati.php", signup)
    check(b"Account e squadra creati" in body, "Signup HTTP completo")
    check(int(scalar("SELECT COUNT(*) FROM squadre")) == count_before + 1, "Signup crea una sola squadra")
    verify = email_token(p["email"], "Verifica account capitano")
    _, body, _, _ = anonymous.request("/capitano/registrati.php", signup)
    check(b"Richiedi un nuovo link" in body and int(scalar("SELECT COUNT(*) FROM squadre")) == count_before + 1, "Doppio invio recupera richiesta pendente senza duplicati")
    _, _, _, _ = anonymous.request("/iscrizione/verifica-email.php?token=" + verify)
    check(scalar("SELECT email_verificata_at FROM capitani WHERE email=?", p["email"]) is None, "GET dello scanner non verifica account")
    csrf = anonymous.csrf("/iscrizione/verifica-email.php?token=" + verify)
    anonymous.request("/iscrizione/verifica-email.php", dict(token=verify, csrf_token=csrf))
    check(scalar("SELECT email_verificata_at FROM capitani WHERE email=?", p["email"]) is not None, "Conferma email richiede POST con CSRF")
    _, body, _, _ = anonymous.request("/iscrizione/verifica-email.php", dict(token=verify, csrf_token=csrf))
    check("già" in body.decode() or b"gia utilizzato" in body, "Replay della verifica respinto")
    captain_a = captain_login("person1@example.invalid")
    captain_b = captain_login("person21@example.invalid")
    for bad in ["invalid", "' OR 1=1 --"]:
        _, body, _, _ = anonymous.request("/iscrizione/giocatore.php?token=" + urllib.parse.quote(bad))
        check(b"person1@example.invalid" not in body and b"Invito non valido" in body, "Token ostile non espone dati")
    minor_id = FIXTURE["giocatore"]
    check(captain_b.request("/iscrizione/modulo-genitore.php?id=" + str(minor_id))[0] == 403, "Altro capitano non scarica modulo minore")
    _, pdf, headers, _ = captain_a.request("/iscrizione/modulo-genitore.php?id=" + str(minor_id))
    check(pdf.startswith(b"%PDF-") and "no-store" in headers.get("Cache-Control", ""), "Proprietario scarica PDF privato senza cache")
    other_player = int(scalar("SELECT g.id FROM giocatori g JOIN squadre s ON s.id=g.id_squadra WHERE s.id_capitano<>? AND g.id_capitano_account IS NULL LIMIT 1", FIXTURE["capitano"]))
    csrf_a = captain_a.csrf("/capitano/giocatori.php")
    before_mail = scalar("SELECT COUNT(*) FROM iscrizioni_outbox")
    _, body, _, _ = captain_a.request("/capitano/giocatori.php", dict(action="copy_link", id_giocatore=other_player, csrf_token=csrf_a))
    check(b"non autorizzato" in body and scalar("SELECT COUNT(*) FROM iscrizioni_outbox") == before_mail, "IDOR invito di altra squadra respinto senza email")
    # The previously invited player completes a minor's registration personally.
    pminor = person(22)
    pminor["data_nascita"] = "2009-12-01"
    invite = email_token(pminor["email"], "Invito iscrizione giocatore")
    player_client = Client()
    csrf_p = player_client.csrf("/iscrizione/giocatore.php?token=" + invite)
    player_client.request("/iscrizione/giocatore.php", dict(pminor, token=invite))
    check(scalar("SELECT codice_fiscale FROM giocatori WHERE email=?", pminor["email"]) is None, "Iscrizione pubblica senza CSRF non salva dati")
    _, body, _, _ = player_client.request("/iscrizione/giocatore.php", dict(pminor, token=invite, csrf_token=csrf_p))
    check(b"Dati salvati" in body, "Modulo giocatore minorenne completato via HTTP")
    minor = sql("SELECT * FROM giocatori WHERE email=?", pminor["email"])[0]
    verify_minor = email_token(pminor["email"], "Verifica email giocatore")
    csrf_p = player_client.csrf("/iscrizione/verifica-email.php?token=" + verify_minor)
    player_client.request("/iscrizione/verifica-email.php", dict(token=verify_minor, csrf_token=csrf_p))
    check(scalar("SELECT stato_iscrizione FROM giocatori WHERE id=?", minor["id"]) == "in_attesa_genitore", "Minore verificato attende autorizzazione cartacea")
    paper = sql("SELECT * FROM autorizzazioni_cartacee WHERE id_giocatore=? ORDER BY id DESC LIMIT 1", minor["id"])[0]
    review_path = "/admin/iscrizioni/partecipante.php?id=" + str(minor["id"])
    staff_csrf = secretary.csrf(review_path)
    paper_data = dict(action="validate_paper", id_cartaceo=paper["id"], riferimento=paper["riferimento"], canale="whatsapp", firma_verificata="1", accetta_privacy="1", accetta_regolamento="1", accetta_responsabilita="1", accetta_foto="0", csrf_token=staff_csrf)
    secretary.request(review_path, dict(paper_data, riferimento="forged"))
    check(scalar("SELECT stato FROM autorizzazioni_cartacee WHERE id=?", paper["id"]) == "generata", "Modulo con riferimento alterato non validato")
    secretary.request(review_path, paper_data)
    check(scalar("SELECT stato_iscrizione FROM giocatori WHERE id=?", minor["id"]) == "completo", "Segreteria valida il modulo WhatsApp; foto negate non bloccano")
    check(int(scalar("SELECT COUNT(*) FROM audit_iscrizioni WHERE azione='modulo_genitore_validato' AND id_giocatore=?", minor["id"])) == 1, "Validazione cartacea tracciata con staff")
    management = email_token(pminor["email"], "Riepilogo iscrizione")
    state_path = "/iscrizione/stato.php?token=" + management
    _, state_body, _, _ = player_client.request(state_path)
    check(b"completo" in state_body, "Pagina privata mostra stato del partecipante")
    _, body, _, _ = player_client.request("/iscrizione/modulo-genitore.php?token=" + management + "&id=999999")
    check(body.startswith(b"%PDF-"), "Download vincolato al token; id esterno ignorato")
    # Real SMTP exchange, attachments, failure and staff retry.
    attached = [m for m in MESSAGES if str(m["To"]) == pminor["email"] and list(m.iter_attachments())]
    check(bool(attached), "SMTP locale riceve email del modulo minore")
    attachments = list(attached[0].iter_attachments())
    check(len(attachments) == 5 and all(a.get_payload(decode=True).startswith(b"%PDF-") for a in attachments), "SMTP consegna modulo e quattro allegati PDF")
    (OUT / "modulo-http.pdf").write_bytes(attachments[0].get_payload(decode=True))
    SMTP_FAIL = True
    secretary.request(review_path, dict(action="resend", csrf_token=staff_csrf))
    failed = sql("SELECT id FROM iscrizioni_outbox WHERE destinatario=? AND stato='errore' ORDER BY id DESC LIMIT 1", pminor["email"])
    check(bool(failed), "Rifiuto SMTP conserva messaggio in errore")
    SMTP_FAIL = False
    queue_csrf = admin.csrf("/admin/iscrizioni/email.php")
    admin.request("/admin/iscrizioni/email.php", dict(id=failed[0]["id"], csrf_token=queue_csrf))
    check(scalar("SELECT stato FROM iscrizioni_outbox WHERE id=?", failed[0]["id"]) == "inviata", "Retry staff invia realmente al server SMTP locale")
    # Stored XSS is rendered as text; identifiers never become SQL fragments.
    team_name = scalar("SELECT nome FROM squadre WHERE id=?", FIXTURE["team"])
    xss = '<img src=x onerror="window.__registration_xss=1">'
    sql("UPDATE squadre SET nome=? WHERE id=?", xss, FIXTURE["team"])
    _, body, _, _ = admin.request("/admin/squadre/dettaglio.php?id=" + str(FIXTURE["team"]))
    check(xss.encode() not in body and b"&lt;img" in body, "XSS memorizzato neutralizzato in output")
    sql("UPDATE squadre SET nome=? WHERE id=?", team_name, FIXTURE["team"])
    _, _, _, _ = admin.request("/admin/iscrizioni/partecipante.php?id=" + urllib.parse.quote("999999 OR 1=1"))
    check(int(scalar("SELECT COUNT(*) FROM admin")) == 3, "Identificatore SQL ostile non modifica gli account")
    # Parallel workers hit the real shared transaction locks, not a serial web server.
    sql("UPDATE tornei SET max_squadre=4")
    applicants = [dict(person(n), nome_squadra="Race " + str(n), colore_squadra="#174a7e", numero_giocatori_previsto="9", password=FIXTURE["password"]) for n in (70, 71)]
    with concurrent.futures.ThreadPoolExecutor(2) as pool:
        results = list(pool.map(lambda data: fx("signup", input=data), applicants))
    check(sum(r["ok"] for r in results) == 1 and int(scalar("SELECT COUNT(*) FROM squadre")) == 4, "Due signup simultanei per ultimo posto: uno solo accettato")
    winner = applicants[next(i for i, r in enumerate(results) if r["ok"])]
    race_token = email_token(winner["email"], "Verifica account capitano")
    with concurrent.futures.ThreadPoolExecutor(2) as pool:
        results = list(pool.map(lambda _: fx("verify", token=race_token), range(2)))
    check(sum(r["ok"] for r in results) == 1, "Due consumi simultanei dello stesso token: un solo successo")
    sql("UPDATE giocatori SET stato_iscrizione='annullato',ritirato_at=NOW(),numero_maglia=NULL WHERE id_squadra=? AND email='person9@example.invalid'", FIXTURE["team"])
    with concurrent.futures.ThreadPoolExecutor(2) as pool:
        results = list(pool.map(lambda n: fx("invite", team=FIXTURE["team"], captain=FIXTURE["capitano"], input=person(n)), (80, 81)))
    check(sum(r["ok"] for r in results) == 1 and int(scalar("SELECT COUNT(*) FROM giocatori WHERE id_squadra=? AND stato_iscrizione<>'annullato'", FIXTURE["team"])) == 10, "Due inviti simultanei per ultimo posto in rosa: uno solo accettato")
    # Close/reopen/invite are exercised through the administrator forms.
    config_csrf = admin.csrf("/admin/iscrizioni/configurazione.php")
    config = dict(max_squadre="5", scadenza_iscrizioni="2998-01-01T12:00", data_inizio="2999-01-01", data_fine="2999-01-30", csrf_token=config_csrf)
    admin.request("/admin/iscrizioni/configurazione.php", dict(config, action="close"))
    check(int(scalar("SELECT iscrizioni_chiuse FROM tornei LIMIT 1")) == 1, "Chiusura amministrativa via HTTP")
    admin.request("/admin/iscrizioni/configurazione.php", dict(action="invite_team", email="person90@example.invalid", csrf_token=config_csrf))
    check(int(scalar("SELECT COUNT(*) FROM inviti_squadra WHERE email='person90@example.invalid'")) == 1, "Invito squadra disponibile dopo la chiusura")
    admin.request("/admin/iscrizioni/configurazione.php", dict(config, action="reopen"))
    check(int(scalar("SELECT iscrizioni_chiuse FROM tornei LIMIT 1")) == 0, "Riapertura amministrativa via HTTP")
    check(all("@example.invalid" in str(m["To"]) for m in MESSAGES), "Nessun destinatario reale contattato")
    (OUT / "http-result.json").write_text(json.dumps(dict(checks=CHECKS, messages=len(MESSAGES), database=FIXTURE["database"], minor_id=minor["id"], management_token=management), indent=2))
    print(f"SUCCESS: {CHECKS} verifiche HTTP/SMTP/concorrenza; {len(MESSAGES)} messaggi catturati solo localmente.", flush=True)


if __name__ == "__main__":
    with MailServer(("127.0.0.1", 13308), SMTP) as server:
        thread = threading.Thread(target=server.serve_forever, daemon=True)
        thread.start()
        try:
            run()
        finally:
            server.shutdown()
