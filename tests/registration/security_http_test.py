"""Additional negative HTTP cases on the isolated fixture from http_test.py."""
import hashlib
import json
import secrets
from pathlib import Path
import http_test as t

result=json.loads((t.OUT / "http-result.json").read_text())
minor=result["minor_id"]
anonymous=t.Client()

def token(kind, expires="DATE_ADD(NOW(),INTERVAL 1 HOUR)", invalidated=False):
    raw=secrets.token_hex(32)
    t.sql("INSERT INTO token_verifica (tipo,token,id_giocatore,scadenza,invalidato_at,created_at) VALUES (?,?,?,"+expires+","+("NOW()" if invalidated else "NULL")+",NOW())",kind,hashlib.sha256(raw.encode()).hexdigest(),minor)
    return raw

for raw,label in [(token("email_verifica","DATE_SUB(NOW(),INTERVAL 1 SECOND)"),"scaduto"),(token("email_verifica",invalidated=True),"invalidato"),(token("invito_giocatore"),"tipo diverso")]:
    _,body,_,_=anonymous.request("/iscrizione/verifica-email.php?token="+raw)
    t.check(b"Link non valido" in body,"Link "+label+" respinto dal controller")
state_path="/iscrizione/stato.php?token="+result["management_token"]
before=int(t.scalar("SELECT COUNT(*) FROM consensi_eventi WHERE id_giocatore=?",minor))
anonymous.request("/iscrizione/stato.php",dict(token=result["management_token"],action="revoke_photo",csrf_token="forged"))
t.check(int(t.scalar("SELECT COUNT(*) FROM consensi_eventi WHERE id_giocatore=?",minor))==before,"Revoca senza CSRF non modifica consensi")
anonymous.request("/iscrizione/conferma-genitore.php",dict(token=token("consenso_genitore"),accetta_privacy="1",accetta_regolamento="1",accetta_foto="1"))
t.check(int(t.scalar("SELECT COUNT(*) FROM consensi_eventi WHERE id_giocatore=?",minor))==before,"Vecchia conferma digitale non aggira la firma cartacea")
staff=t.staff_login("admin")
team_path="/admin/squadre/dettaglio.php?id="+str(t.FIXTURE["team"])
before=t.scalar("SELECT autorizzata FROM squadre WHERE id=?",t.FIXTURE["team"])
staff.request(team_path+"&action=approve")
t.check(t.scalar("SELECT autorizzata FROM squadre WHERE id=?",t.FIXTURE["team"])==before,"GET non approva la squadra")
staff.request(team_path,dict(action="approve",csrf_token="forged"))
t.check(t.scalar("SELECT autorizzata FROM squadre WHERE id=?",t.FIXTURE["team"])==before,"Approvazione senza CSRF respinta")
forged_origin=t.Client()
_,body,_,url=forged_origin.request("/admin/login.php",dict(username="registration_admin",password=t.FIXTURE["password"]),origin="https://attacker.invalid")
t.check("login" in url and b"Credenziali non valide" in body,"Login staff da origine esterna respinto")
cap=t.captain_login("person1@example.invalid")
csrf=cap.csrf("/capitano/giocatori.php")
before=t.scalar("SELECT stato_iscrizione FROM giocatori WHERE id=?",minor)
cap.request("/capitano/giocatori.php",dict(action="delete",id_giocatore=minor,csrf_token=csrf))
t.check(t.scalar("SELECT stato_iscrizione FROM giocatori WHERE id=?",minor)==before,"Capitano non ritira un partecipante di altra squadra")
csrf=cap.csrf("/capitano/profilo-giocatore.php")
forged=t.person(21)
before=t.sql("SELECT nome,cognome,codice_fiscale FROM giocatori WHERE id=?",minor)
cap.request("/capitano/profilo-giocatore.php",dict(forged,id_giocatore=minor,csrf_token=csrf))
t.check(t.sql("SELECT nome,cognome,codice_fiscale FROM giocatori WHERE id=?",minor)==before,"ID forgiato nel profilo non aggiorna un altro partecipante")
adult_token=t.fx("management_token",id=int(t.scalar("SELECT id FROM giocatori WHERE id_capitano_account=?",t.FIXTURE["capitano"])))["result"]
t.check(anonymous.request("/iscrizione/modulo-genitore.php?token="+adult_token+"&id="+str(minor))[0]==403,"Token di un adulto non permette di scaricare il modulo di un minore")
# A paper authorization signed against a different document version cannot be accepted.
paper=t.sql("SELECT * FROM autorizzazioni_cartacee WHERE id_giocatore=? AND stato='validata' ORDER BY id DESC LIMIT 1",minor)[0]
snapshot=json.loads(paper["versioni_documenti"])
snapshot["privacy"]["sha256"]="0"*64
t.sql("UPDATE autorizzazioni_cartacee SET stato='generata',versioni_documenti=? WHERE id=?",json.dumps(snapshot),paper["id"])
path="/admin/iscrizioni/partecipante.php?id="+str(minor)
csrf=staff.csrf(path)
_,body,_,_=staff.request(path,dict(action="validate_paper",csrf_token=csrf,id_cartaceo=paper["id"],riferimento=paper["riferimento"],canale="consegna",firma_verificata="1",accetta_privacy="1",accetta_regolamento="1",accetta_responsabilita="1",accetta_foto="0"))
t.check(b"documenti sono cambiati" in body and t.scalar("SELECT stato FROM autorizzazioni_cartacee WHERE id=?",paper["id"])=="generata","Modulo riferito a documenti diversi non viene validato")
t.sql("UPDATE autorizzazioni_cartacee SET stato='validata',versioni_documenti=? WHERE id=?",paper["versioni_documenti"],paper["id"])
(t.OUT / "security-http-result.json").write_text(json.dumps({"checks":t.CHECKS},indent=2))
print(f"SUCCESS: {t.CHECKS} verifiche HTTP negative aggiuntive.")
