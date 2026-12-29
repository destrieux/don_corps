#!/usr/bin/env python3
"""
Service OCR des formulaires de don du corps, appelé par CiviCRM.

C'est CiviCRM qui envoie les PDF et qui vient chercher les résultats : ce serveur
n'a jamais besoin de joindre CiviCRM.

  POST   /travaux                  corps = le PDF (Content-Type: application/pdf)
                                   en-têtes facultatifs : X-Reference (identifiant côté CiviCRM),
                                   X-Masque-Carte (format du n° de carte, ex. 37#AAAA-NNNNN)
                                   -> 201 {"id": "...", "etat": "en_attente", "position": n}
  GET    /travaux/<id>             -> {"id", "etat", "position"?, "erreur"?, "resultat"?, "pages"?}
                                   etat : en_attente | en_cours | termine | erreur
  GET    /travaux/<id>/pages/<n>   -> page n du modèle, recalée (image/jpeg), pour la validation
  DELETE /travaux/<id>             -> efface le PDF, le résultat et les images
  POST   /tampon                   JSON {"pdf": base64, "compression": "aucune|gris|bitmap", "dpi": 200,
                                   "textes": [{"page_scan", "matrice", "dpi", "boite", "texte"}]}
                                   -> le PDF allégé, avec les textes écrits à l'emplacement des zones
  GET    /sante                    -> {"ok": true, "version": "1.0.0", "en_attente": n, "modeles": [...]}

Toutes les requêtes demandent l'en-tête « Authorization: Bearer <jeton> ».
Les travaux sont traités un par un (une seule carte graphique) et conservés sur disque :
un redémarrage reprend ceux qui étaient en attente. Un travail non récupéré est effacé
au bout de JOURS_CONSERVATION jours (données personnelles).

Lancement :
  OCR_JETON=... python3 serveur_ocr.py --port 8765 --modeles modeles --travaux travaux
"""
import argparse
import contextlib
import hmac
import io
import json
import os
import queue
import re
import shutil
import subprocess
import sys
import threading
import time
import traceback
import uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import ocr_zones  # noqa: E402
from PIL import Image  # noqa: E402

TAILLE_MAX = 40 * 1024 * 1024        # 40 Mo par PDF
JOURS_CONSERVATION = 7

# Version du serveur (fichier VERSION livré avec l'extension don_corps, copié par installer.sh) :
# renvoyée par /sante, CiviCRM la compare à celle de son propre dossier serveur-ocr/.
try:
    VERSION = (Path(__file__).resolve().parent / "VERSION").read_text(encoding="utf-8").strip() or "inconnue"
except OSError:
    VERSION = "inconnue"
SEUIL_BITMAP = 165                   # gris -> noir en dessous (0 = noir, 255 = blanc)
ID_VALIDE = re.compile(r"^[0-9a-f]{32}$")


class Travaux:
    """File d'attente persistante : un répertoire par travail."""

    def __init__(self, racine: Path, modeles: list):
        self.racine = racine
        self.modeles = modeles
        self.racine.mkdir(parents=True, exist_ok=True)
        self.file = queue.Queue()
        self.verrou = threading.Lock()
        self.ordre = []                       # identifiants en attente, dans l'ordre
        for d in sorted(self.racine.iterdir(), key=lambda p: p.stat().st_mtime):
            etat = self.lire_etat(d.name)
            if etat and etat["etat"] in ("en_attente", "en_cours"):
                self.ecrire_etat(d.name, etat="en_attente")
                self.ordre.append(d.name)
                self.file.put(d.name)

    # --- état sur disque -------------------------------------------------
    def dossier(self, tid: str) -> Path:
        return self.racine / tid

    def lire_etat(self, tid: str):
        f = self.dossier(tid) / "etat.json"
        try:
            return json.loads(f.read_text(encoding="utf-8"))
        except (OSError, json.JSONDecodeError):
            return None

    def ecrire_etat(self, tid: str, **valeurs):
        with self.verrou:
            etat = self.lire_etat(tid) or {"id": tid}
            etat.update(valeurs, maj=time.strftime("%Y-%m-%dT%H:%M:%S"))
            tmp = self.dossier(tid) / "etat.json.tmp"
            tmp.write_text(json.dumps(etat, ensure_ascii=False), encoding="utf-8")
            tmp.replace(self.dossier(tid) / "etat.json")
            return etat

    # --- opérations --------------------------------------------------------
    def ajouter(self, pdf: bytes, reference: str = None, masque: str = None) -> dict:
        tid = uuid.uuid4().hex
        d = self.dossier(tid)
        d.mkdir()
        (d / "document.pdf").write_bytes(pdf)
        etat = self.ecrire_etat(tid, etat="en_attente", reference=reference, masque_carte=masque,
                                recu=time.strftime("%Y-%m-%dT%H:%M:%S"))
        with self.verrou:
            self.ordre.append(tid)
        self.file.put(tid)
        return dict(etat, position=self.position(tid))

    def position(self, tid: str):
        with self.verrou:
            return self.ordre.index(tid) + 1 if tid in self.ordre else None

    def supprimer(self, tid: str) -> bool:
        with self.verrou:
            if tid in self.ordre:
                self.ordre.remove(tid)
        d = self.dossier(tid)
        if d.is_dir():
            shutil.rmtree(d, ignore_errors=True)
            return True
        return False

    def purger(self):
        limite = time.time() - JOURS_CONSERVATION * 86400
        for d in self.racine.iterdir():
            if d.is_dir() and d.stat().st_mtime < limite:
                etat = self.lire_etat(d.name) or {}
                if etat.get("etat") != "en_cours":
                    self.supprimer(d.name)

    # --- traitement --------------------------------------------------------
    def boucle(self):
        while True:
            tid = self.file.get()
            if not self.dossier(tid).is_dir():          # supprimé entre-temps
                continue
            self.ecrire_etat(tid, etat="en_cours", debut=time.strftime("%Y-%m-%dT%H:%M:%S"))
            journal = io.StringIO()
            try:
                with contextlib.redirect_stderr(journal):
                    resultat, pages = self.traiter(tid)
                d = self.dossier(tid)
                (d / "pages").mkdir(exist_ok=True)
                for p, img in pages.items():
                    img.convert("L").save(d / "pages" / f"{p}.jpg", quality=85)
                (d / "resultat.json").write_text(json.dumps(resultat, ensure_ascii=False),
                                                 encoding="utf-8")
                self.ecrire_etat(tid, etat="termine", pages=sorted(pages),
                                 fin=time.strftime("%Y-%m-%dT%H:%M:%S"))
            except BaseException as e:                   # SystemExit compris (modèle inconnu)
                journal.write(traceback.format_exc())
                if self.dossier(tid).is_dir():
                    self.ecrire_etat(tid, etat="erreur", erreur=str(e) or e.__class__.__name__)
            finally:
                if self.dossier(tid).is_dir():
                    (self.dossier(tid) / "journal.txt").write_text(journal.getvalue(),
                                                                    encoding="utf-8")
                with self.verrou:
                    if tid in self.ordre:
                        self.ordre.remove(tid)
                ocr_zones._PAGES.clear()                 # libère la mémoire des pages
                self.purger()

    def traiter(self, tid: str):
        pdf = str(self.dossier(tid) / "document.pdf")
        confs = ocr_zones.charger_modeles(self.modeles)  # relu à chaque fois : modèles modifiables
        conf, rapport = ocr_zones.identifier(pdf, confs)
        masque = (self.lire_etat(tid) or {}).get("masque_carte")
        if masque:                                         # format envoyé par CiviCRM
            conf["zones"] = {k: dict(v) for k, v in conf["zones"].items()}
            ocr_zones.regler_masque_carte(conf, masque)
        pages = {}
        resultat = ocr_zones.extraire(pdf, conf, pages)
        resultat["formulaire"] = rapport
        if not rapport["fiable"]:
            resultat["incertains"].append("formulaire")
        return resultat, pages


def compresser(pdf: bytes, mode: str = "gris", dpi: int = 200) -> bytes:
    """Allège un PDF scanné : chaque page est refaite en image à `dpi` (200 par défaut),
    en niveaux de gris (JPEG) ou en noir et blanc (« bitmap », 1 bit par point : le plus
    léger pour des formulaires). La taille des pages en points ne change pas, ce qui garde
    l'emplacement des zones pour l'écriture qui suit."""
    import glob
    import tempfile as _tf
    if mode not in ("gris", "bitmap"):
        return pdf
    with _tf.TemporaryDirectory() as tmp:
        src = Path(tmp) / "source.pdf"
        src.write_bytes(pdf)
        subprocess.run(["pdftoppm", "-r", str(dpi), "-gray", "-png", str(src), str(Path(tmp) / "p")],
                       check=True, capture_output=True)
        fichiers = sorted(glob.glob(str(Path(tmp) / "p-*.png")),
                          key=lambda f: int(re.search(r"-(\d+)\.png$", f).group(1)))
        pages = []
        for f in fichiers:
            im = Image.open(f).convert("L")
            if mode == "bitmap":
                # seuil fixe (pas de tramage) : texte et traits nets, fond blanc propre
                im = im.point(lambda v: 255 if v > SEUIL_BITMAP else 0).convert("1", dither=Image.Dither.NONE)
            pages.append(im)
        sortie = io.BytesIO()
        options = {"quality": 60} if mode == "gris" else {}
        pages[0].save(sortie, "PDF", save_all=True, append_images=pages[1:], resolution=dpi, **options)
        return sortie.getvalue()


def tamponner(pdf: bytes, textes: list) -> bytes:
    """Écrit des textes sur un PDF scanné, à l'emplacement des zones du modèle.

    Chaque texte donne la boîte de la zone dans le repère du formulaire de référence, la
    page du scan, la matrice de recalage (scan -> référence, calculée à la lecture) et la
    résolution de rendu. On applique l'inverse de la matrice pour retrouver la zone sur le
    scan, puis on convertit les pixels en points PDF. Le texte est ajouté dans un calque
    par-dessus la page (pypdf + reportlab), le scan lui-même n'est pas modifié."""
    import io as _io
    import numpy as np
    from pypdf import PdfReader, PdfWriter
    from reportlab.pdfgen import canvas

    # pages copiées dans le « writer » avant toute modification (obligatoire depuis pypdf 7)
    ecrivain = PdfWriter(clone_from=PdfReader(_io.BytesIO(pdf)))
    par_page = {}
    for t in textes:
        par_page.setdefault(int(t["page_scan"]), []).append(t)
    for n, page in enumerate(ecrivain.pages, start=1):
        if n in par_page:
            if page.get("/Rotate", 0):
                page.transfer_rotation_to_content()   # repère = page telle qu'affichée
            boite_page = page.cropbox
            l0, haut = float(boite_page.left), float(boite_page.top)
            largeur, hauteur = float(boite_page.width), float(boite_page.height)
            calque = _io.BytesIO()
            c = canvas.Canvas(calque, pagesize=(float(page.mediabox.width), float(page.mediabox.height)))
            for t in par_page[n]:
                M = np.vstack([np.array(t["matrice"], dtype=float), [0, 0, 1]])
                inv = np.linalg.inv(M)                 # référence -> scan
                x0, y0, x1, y1 = t["boite"]
                coins = inv @ np.array([[x0, x1, x0, x1], [y0, y0, y1, y1], [1, 1, 1, 1]], dtype=float)
                k = 72.0 / float(t.get("dpi", 200))
                gx, dx = coins[0].min() * k, coins[0].max() * k
                hy, by = coins[1].min() * k, coins[1].max() * k
                taille = max(7.0, min(11.0, (by - hy) * 0.5))   # proche de la taille du texte imprimé
                c.setFillColorRGB(0.05, 0.2, 0.6)
                c.setFont("Helvetica-Bold", taille)
                texte = str(t["texte"])
                while taille > 6 and c.stringWidth(texte, "Helvetica-Bold", taille) > (dx - gx) * 0.95:
                    taille -= 0.5
                    c.setFont("Helvetica-Bold", taille)
                # ligne de base aux 2/3 de la hauteur de la zone, un peu après son début
                c.drawString(l0 + gx + 4, haut - (hy + (by - hy) * 0.68), texte)
            c.save()
            calque.seek(0)
            page.merge_page(PdfReader(calque).pages[0])
    sortie = _io.BytesIO()
    ecrivain.write(sortie)
    return sortie.getvalue()


def fabriquer_gestionnaire(travaux: Travaux, jeton: str):
    class Gestionnaire(BaseHTTPRequestHandler):
        server_version = "ServeurOCR/" + VERSION

        def log_message(self, fmt, *args):          # journal sans données personnelles
            sys.__stderr__.write("%s %s\n" % (self.log_date_time_string(), fmt % args))

        def _envoyer(self, code: int, corps=None, type_="application/json"):
            if isinstance(corps, (dict, list)):
                corps = json.dumps(corps, ensure_ascii=False).encode("utf-8")
                type_ = "application/json; charset=utf-8"
            corps = corps or b""
            self.send_response(code)
            self.send_header("Content-Type", type_)
            self.send_header("Content-Length", str(len(corps)))
            self.end_headers()
            self.wfile.write(corps)

        def _autorise(self) -> bool:
            recu = self.headers.get("Authorization", "")
            ok = recu.startswith("Bearer ") and hmac.compare_digest(recu[7:].strip(), jeton)
            if not ok:
                self._envoyer(401, {"erreur": "jeton absent ou invalide"})
            return ok

        def _chemin(self):
            return [p for p in self.path.split("?")[0].split("/") if p]

        def do_GET(self):
            if not self._autorise():
                return
            c = self._chemin()
            if c == ["sante"]:
                return self._envoyer(200, {"ok": True, "version": VERSION, "en_attente": len(travaux.ordre),
                                           "modeles": [str(m) for m in travaux.modeles]})
            if len(c) >= 2 and c[0] == "travaux" and ID_VALIDE.match(c[1]):
                etat = travaux.lire_etat(c[1])
                if not etat:
                    return self._envoyer(404, {"erreur": "travail inconnu"})
                if len(c) == 2:
                    if etat["etat"] == "en_attente":
                        etat["position"] = travaux.position(c[1])
                    if etat["etat"] == "termine":
                        f = travaux.dossier(c[1]) / "resultat.json"
                        etat["resultat"] = json.loads(f.read_text(encoding="utf-8"))
                    return self._envoyer(200, etat)
                if len(c) == 4 and c[2] == "pages" and c[3].isdigit():
                    f = travaux.dossier(c[1]) / "pages" / f"{int(c[3])}.jpg"
                    if f.is_file():
                        return self._envoyer(200, f.read_bytes(), "image/jpeg")
                    return self._envoyer(404, {"erreur": "page inconnue"})
            self._envoyer(404, {"erreur": "adresse inconnue"})

        def do_POST(self):
            if not self._autorise():
                return
            if self._chemin() == ["tampon"]:
                taille = int(self.headers.get("Content-Length") or 0)
                if taille <= 0 or taille > 2 * TAILLE_MAX:
                    return self._envoyer(413, {"erreur": "taille invalide"})
                try:
                    import base64
                    demande = json.loads(self.rfile.read(taille))
                    pdf = base64.b64decode(demande["pdf"])
                    pdf = compresser(pdf, demande.get("compression", "aucune"), int(demande.get("dpi", 200)))
                    if demande.get("textes"):
                        pdf = tamponner(pdf, demande["textes"])
                except ImportError as e:
                    return self._envoyer(500, {"erreur": f"bibliothèque manquante sur le serveur OCR : {e.name} "
                                                         "(pip install pypdf reportlab)"})
                except Exception as e:
                    return self._envoyer(400, {"erreur": f"tampon impossible : {e}"})
                return self._envoyer(200, pdf, "application/pdf")
            if self._chemin() != ["travaux"]:
                return self._envoyer(404, {"erreur": "adresse inconnue"})
            taille = int(self.headers.get("Content-Length") or 0)
            if taille <= 0 or taille > TAILLE_MAX:
                return self._envoyer(413, {"erreur": f"taille invalide (max {TAILLE_MAX // 2**20} Mo)"})
            pdf = self.rfile.read(taille)
            if not pdf.startswith(b"%PDF"):
                return self._envoyer(415, {"erreur": "le contenu n'est pas un PDF"})
            ref = (self.headers.get("X-Reference") or "")[:64] or None
            masque = (self.headers.get("X-Masque-Carte") or "")[:40] or None
            self._envoyer(201, travaux.ajouter(pdf, ref, masque))

        def do_DELETE(self):
            if not self._autorise():
                return
            c = self._chemin()
            if len(c) == 2 and c[0] == "travaux" and ID_VALIDE.match(c[1]):
                etat = travaux.lire_etat(c[1])
                if etat and etat["etat"] == "en_cours":
                    return self._envoyer(409, {"erreur": "travail en cours de traitement"})
                ok = travaux.supprimer(c[1])
                return self._envoyer(200 if ok else 404, {"supprime": ok})
            self._envoyer(404, {"erreur": "adresse inconnue"})

    return Gestionnaire


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--hote", default="0.0.0.0")
    ap.add_argument("--port", type=int, default=8765)
    ap.add_argument("--modeles", default=str(Path(__file__).resolve().parent / "modeles"))
    ap.add_argument("--travaux", default=str(Path(__file__).resolve().parent / "travaux"))
    a = ap.parse_args()
    jeton = os.environ.get("OCR_JETON", "")
    if len(jeton) < 24:
        sys.exit("Définissez OCR_JETON (au moins 24 caractères), par exemple : openssl rand -hex 32")
    travaux = Travaux(Path(a.travaux), [a.modeles])
    threading.Thread(target=travaux.boucle, daemon=True).start()
    serveur = ThreadingHTTPServer((a.hote, a.port), fabriquer_gestionnaire(travaux, jeton))
    print(f"Service OCR à l'écoute sur {a.hote}:{a.port}, modèles : {a.modeles}", file=sys.stderr)
    serveur.serve_forever()


if __name__ == "__main__":
    main()
