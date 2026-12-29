#!/usr/bin/env python3
"""
OCR par zones de formulaires manuscrits (modèle fixe) avec Ollama.

Les modèles de formulaire (un fichier de zones .json + ses images de référence par version)
sont rangés dans un répertoire, par défaut « modeles » :
  modeles/zones_tours.json   modeles/ref-1.png  ref-2.png  ref-3.png
  modeles/zones_bo2023.json  modeles/bo-1.png   bo-2.png
Le script reconnaît la version et l'ordre des pages de chaque scan, puis applique le bon masque.

Usage :
  # 0. Une fois : télécharger les fichiers de référence et vérifier l'installation
  python3 ocr_zones.py preparer [modeles]            (--forcer : tout retélécharger)

  # 1. Vérifier les zones (dessine les rectangles sur la page)
  python3 ocr_zones.py calibrer formulaire.pdf [modeles]

  # 2. Extraire les champs -> JSON sur la sortie standard
  python3 ocr_zones.py extraire formulaire.pdf [modeles] > resultat.json

  [modeles] : répertoire et/ou fichiers .json ; sans rien, le répertoire « modeles ».

Fichiers téléchargés par « preparer » (dossier OCR_DONNEES, sinon à côté du script) :
  prenoms.zip           fichier national des prénoms de l'Insee (naissances depuis 1900)
  communes_cache.json   liste officielle des communes (geo.api.gouv.fr), renouvelée tous les 90 jours

Dépendances : Pillow et OpenCV (pip install pillow opencv-python-headless),
              poppler (apt install poppler-utils : pdftoppm, pdfinfo), Ollama.
"""
import base64
import io
import json
import os
import subprocess
import sys
import tempfile
import time
import urllib.parse
import urllib.request
from pathlib import Path

from PIL import Image, ImageDraw, ImageOps

OLLAMA_URL = "http://localhost:11434/api/chat"
MODELE = "qwen3-vl:8b-instruct"   # variante sans phase de « réflexion » (plus rapide, pas de boucles)
DPI = 200
MARGE = 0.15          # marge ajoutée autour de chaque zone (15 % de sa taille) pour absorber les décalages du scan
SEUIL_CASE = 0.08     # proportion de pixels noirs au-delà de laquelle une case est considérée cochée
ECART_GROUPE = 0.10   # dans un groupe, la case cochée doit avoir au moins 10 points de noir de plus que la suivante
SEUIL_VIDE = 0.003     # zone de texte considérée vide sous 0,3 % d'encre ajoutée
SEUIL_SIGNATURE = 0.005 # encre ajoutée (0,5 % de la zone) au-delà de laquelle on considère la zone signée
MIN_GROUPE = 0.03     # ... et avoir au moins 3 % de pixels noirs

CONSIGNES = {
    "texte": "Recopie exactement le texte manuscrit de cette image.",
    "nom":   "Recopie exactement le nom manuscrit de cette image, en respectant l'orthographe lettre par lettre.",
    "date":  "Recopie la date manuscrite de cette image au format JJ/MM/AAAA.",
    "chiffres": "Recopie uniquement les chiffres manuscrits de cette image, sans espaces.",
    "courriel": ("Recopie exactement l'adresse e-mail manuscrite de cette image, en minuscules, "
                 "sans espaces, avec le caractère @."),
    "commune": ("Cette image contient le nom manuscrit d'une commune (ville ou village), "
                "le plus souvent française. Recopie ce nom de commune lettre par lettre, "
                "avec les traits d'union et les articles (Le, La, Saint-…) tels qu'écrits. "
                "C'est une commune qui existe : en cas d'hésitation entre deux lectures, "
                "choisis celle qui correspond à une commune réelle. "
                "N'ajoute ni département ni code postal."),
}

GEOCODAGE_URL = "https://data.geopf.fr/geocodage/search/"
SEUIL_COMMUNE = 0.75   # score minimal (0 à 1) pour accepter automatiquement la commune proposée
ECART_HOMONYMES = 0.05 # si le 2e candidat (autre commune) est aussi proche, on signale une ambiguïté
SEUIL_ADRESSE = 0.80   # accord minimal (rue, code postal, ville) pour accepter l'adresse proposée
# zones dont le contenu peut être imprimé OU manuscrit (option "consigne" de la zone)
REGLES_IMPRIME = (" Réponds uniquement par le texte lu, sans commentaire. "
                  "Si la zone ne contient que des pointillés ou rien, réponds VIDE. "
                  "Si c'est illisible, réponds ??.")
REGLES = (" Ignore le texte imprimé (libellés, pointillés, deux-points) : ne recopie que "
          "l'écriture manuscrite. Réponds uniquement par le texte lu, sans commentaire. "
          "Si la zone est vide, réponds VIDE. Si c'est illisible, réponds ??.")


_PAGES = {}


def page_en_image(pdf: str, page: int) -> Image.Image:
    """Convertit une page du PDF en image (niveaux de gris). Mise en cache."""
    if (pdf, page) in _PAGES:
        return _PAGES[(pdf, page)]
    _PAGES[(pdf, page)] = _page_en_image(pdf, page)
    return _PAGES[(pdf, page)]


def _page_en_image(pdf: str, page: int) -> Image.Image:
    if not pdf.lower().endswith(".pdf"):
        return preparer_image(Image.open(pdf))
    with tempfile.TemporaryDirectory() as tmp:
        sortie = Path(tmp) / "p"
        subprocess.run(["pdftoppm", "-png", "-r", str(DPI), "-f", str(page), "-l", str(page),
                        pdf, str(sortie)], check=True)
        fichier = next(Path(tmp).glob("p*.png"))
        return preparer_image(Image.open(fichier).copy())


# --- Prétraitement des scans peu contrastés ou écrits à l'encre claire ---------------------
# Un scan net n'est pas modifié. Pour les autres, deux corrections :
# 1. page terne (fond gris, ombre, impression pâle) : fond ramené au blanc et contraste étiré ;
# 2. encre claire (bleu, stylo faible, crayon) : une deuxième image, `img.encre`, prend pour chaque
#    point le canal de couleur le plus sombre (l'encre bleue y ressort) sur un fond blanchi. Elle
#    sert quand la zone paraît vide ou pâle sur l'image normale.
PRETRAITEMENT = os.environ.get("OCR_PRETRAITEMENT", "1") != "0"   # OCR_PRETRAITEMENT=0 : désactivé
FOND_CLAIR = 215       # fond de page plus sombre que cela (sur 255) : page à corriger
NOIR_FRANC = 100       # noir de l'imprimé plus clair que cela : page à corriger
SEUIL_ENCRE = 205      # sur l'image `encre` (fond = 255), point considéré comme de l'encre
ENCRE_PALE = 90        # encre plus claire que cela : la zone est renforcée avant la lecture


def _fond(a):
    """Luminosité du papier en chaque point (sans l'écriture), pour compenser ombres et teinte."""
    import cv2
    import numpy as np
    h, l = a.shape
    petit = cv2.resize(a, (max(1, l // 4), max(1, h // 4)), interpolation=cv2.INTER_AREA)
    fond = cv2.medianBlur(cv2.dilate(petit, np.ones((15, 15), np.uint8)), 21)
    fond = np.maximum(fond, 0.6 * np.median(fond))       # un aplat sombre imprimé n'est pas du papier
    return cv2.resize(fond.astype(np.float32), (l, h), interpolation=cv2.INTER_LINEAR)


def _blanchir(a):
    """Image dont le papier est ramené à 255."""
    import numpy as np
    return np.clip(a.astype(np.float32) * 255.0 / np.maximum(_fond(a), 1.0), 0, 255)


def preparer_image(im: Image.Image) -> Image.Image:
    """Page en niveaux de gris, corrigée si elle est terne ; `.encre` = image de l'encre."""
    import cv2
    import numpy as np
    gris = ImageOps.grayscale(im)
    if not PRETRAITEMENT:
        return gris
    a = np.array(gris)
    noir = float(np.percentile(a, 0.5))
    clair = float(np.percentile(_fond(a), 5))
    if clair < FOND_CLAIR or noir > NOIR_FRANC:
        n = _blanchir(a)
        bas = min(float(np.percentile(n, 0.5)), 180.0)
        gris = Image.fromarray(np.clip((n - bas) * 255.0 / (245.0 - bas), 0, 255).astype(np.uint8))
        print(f"  page terne corrigée (fond {clair:.0f}, noir {noir:.0f})", file=sys.stderr)
    # léger flou : le grain du scanner et du JPEG ne doit pas passer pour de l'encre
    sombre = cv2.GaussianBlur(np.array(im.convert("RGB")).min(axis=2), (3, 3), 0)
    gris.encre = Image.fromarray(_blanchir(sombre).astype(np.uint8))
    return gris


MIN_POINTS_ALIGNEMENT = 40   # en dessous, le recalage est jugé peu fiable


def aligner(img: Image.Image, ref_path: str):
    """Recale une page scannée sur l'image du formulaire vierge de référence.

    Repère des points caractéristiques communs (traits, textes imprimés) avec OpenCV,
    calcule le déplacement + rotation + échelle du scan, et redresse la page pour qu'elle
    se superpose exactement à la référence. Renvoie (image_recalée, infos).
    """
    import cv2
    import numpy as np
    ref = cv2.imread(ref_path, cv2.IMREAD_GRAYSCALE)
    if ref is None:
        raise FileNotFoundError(f"image de référence introuvable : {ref_path}")
    scan = np.array(img)
    # on travaille à échelle réduite pour la détection (plus rapide), puis on corrige
    f = 1000 / max(ref.shape)
    ref_p = cv2.resize(ref, None, fx=f, fy=f, interpolation=cv2.INTER_AREA)
    fs = 1000 / max(scan.shape)
    scan_p = cv2.resize(scan, None, fx=fs, fy=fs, interpolation=cv2.INTER_AREA)
    orb = cv2.ORB_create(5000)
    k1, d1 = orb.detectAndCompute(ref_p, None)
    k2, d2 = orb.detectAndCompute(scan_p, None)
    infos = {"reference": ref_path, "points": 0, "fiable": False}
    if d1 is None or d2 is None:
        return img.resize((ref.shape[1], ref.shape[0])), infos
    paires = cv2.BFMatcher(cv2.NORM_HAMMING).knnMatch(d2, d1, k=2)
    bons = [m for m, n in (p for p in paires if len(p) == 2) if m.distance < 0.75 * n.distance]
    if len(bons) < 4:
        return img.resize((ref.shape[1], ref.shape[0])), infos
    src = np.float32([k2[m.queryIdx].pt for m in bons]) / fs
    dst = np.float32([k1[m.trainIdx].pt for m in bons]) / f
    # déplacement + rotation + échelle uniforme : ce que fait un scanner
    M, masque = cv2.estimateAffinePartial2D(src, dst, method=cv2.RANSAC,
                                            ransacReprojThreshold=4.0)
    if M is None:
        return img.resize((ref.shape[1], ref.shape[0])), infos
    points = int(masque.sum())
    angle = float(np.degrees(np.arctan2(M[1, 0], M[0, 0])))
    echelle = float(np.hypot(M[0, 0], M[1, 0]))
    # 2e étape : affinage précis (au pixel près) par corrélation d'images (ECC).
    # Modèle affine complet : corrige aussi un étirement différent en largeur et en
    # hauteur (fréquent avec les scanners à défilement), que la 1re étape ne peut pas voir.
    M, affine = _affiner_ecc(ref, scan, M)
    infos["affinage"] = affine
    redresse = cv2.warpAffine(scan, M, (ref.shape[1], ref.shape[0]),
                              flags=cv2.INTER_LINEAR, borderValue=255)
    infos.update(points=points, matrice=[[float(v) for v in ligne] for ligne in M],
                 taille_scan=[int(scan.shape[1]), int(scan.shape[0])],
                 decalage_px=[round(float(M[0, 2])), round(float(M[1, 2]))],
                 rotation_deg=round(angle, 2), echelle=round(echelle, 4),
                 fiable=points >= MIN_POINTS_ALIGNEMENT and abs(angle) < 5
                        and 0.9 < echelle < 1.1)
    return Image.fromarray(redresse), infos


def _affiner_ecc(ref, scan, M):
    """Affine la transformation M (scan -> référence) par maximisation de la corrélation
    (cv2.findTransformECC). Travaille à mi-résolution, sur des images légèrement floutées
    pour ne comparer que la structure imprimée. Renvoie (M_affinée, réussi)."""
    import cv2
    import numpy as np
    h, w = ref.shape
    grossier = cv2.warpAffine(scan, M, (w, h), flags=cv2.INTER_LINEAR, borderValue=255)
    k = 0.5
    a = cv2.GaussianBlur(cv2.resize(ref, None, fx=k, fy=k, interpolation=cv2.INTER_AREA), (5, 5), 0)
    b = cv2.GaussianBlur(cv2.resize(grossier, None, fx=k, fy=k, interpolation=cv2.INTER_AREA), (5, 5), 0)
    W = np.eye(2, 3, dtype=np.float32)
    try:
        _, W = cv2.findTransformECC(a.astype(np.float32), b.astype(np.float32), W,
                                    cv2.MOTION_AFFINE,
                                    (cv2.TERM_CRITERIA_EPS | cv2.TERM_CRITERIA_COUNT, 200, 1e-6),
                                    None, 5)
    except cv2.error:
        return M, False
    W[:, 2] /= k                     # translation ramenée à pleine résolution
    # garde-fou : l'affinage ne doit corriger que de petites erreurs
    if np.abs(W[:, :2] - np.eye(2)).max() > 0.03 or np.abs(W[:, 2]).max() > 40:
        return M, False
    # W envoie un point de la référence vers l'image grossièrement recalée ;
    # on compose : scan -> grossier (M) -> référence (inverse de W)
    W3 = np.vstack([W, [0, 0, 1]])
    M3 = np.vstack([M, [0, 0, 1]])
    return (np.linalg.inv(W3) @ M3)[:2].astype(np.float64), True


def page_preparee(pdf: str, page: int, conf: dict, rapport: dict = None) -> Image.Image:
    """Page `page` DU MODÈLE : retrouve la page correspondante du scan (identification),
    la convertit en image puis la recale sur la référence si "references" est défini."""
    page_scan = conf.get("_pages_scan", {}).get(page, page)
    img = page_en_image(pdf, page_scan)
    ref = conf.get("references", {}).get(str(page))
    if not ref:
        return img
    ref = str(Path(conf.get("_dossier", ".")) / ref)
    encre = getattr(img, "encre", None)
    img, infos = aligner(img, ref)
    if encre is not None:
        import cv2
        import numpy as np
        if infos.get("matrice"):                # même redressement que la page
            encre = Image.fromarray(cv2.warpAffine(np.array(encre), np.array(infos["matrice"]), img.size,
                                                   flags=cv2.INTER_LINEAR, borderValue=255))
        img.encre = encre if encre.size == img.size else encre.resize(img.size)
    etat = "OK" if infos["fiable"] else "PEU FIABLE"
    print(f"  recalage page {page}: {etat}  {infos.get('points')} points, "
          f"décalage {infos.get('decalage_px')} px, rotation {infos.get('rotation_deg')}°",
          file=sys.stderr)
    if rapport is not None:
        infos["page_scan"] = page_scan          # page du PDF scanné (pour y écrire ensuite)
        infos["dpi"] = DPI
        rapport[str(page)] = infos
    return img


def nombre_pages(pdf: str) -> int:
    """Nombre de pages du PDF (pdfinfo, fourni avec poppler). Une image compte pour 1."""
    if not pdf.lower().endswith(".pdf"):
        return 1
    r = subprocess.run(["pdfinfo", pdf], capture_output=True, text=True)
    if r.returncode != 0:
        raise SystemExit(f"Impossible de lire {pdf} : {r.stderr.strip() or 'PDF illisible'}")
    sortie = r.stdout
    for ligne in sortie.splitlines():
        if ligne.startswith("Pages:"):
            return int(ligne.split()[1])
    return 1


def boites_de(zone: dict) -> list:
    """Une zone a une "boite", ou plusieurs "boites" (champ écrit sur deux morceaux de ligne)."""
    return zone.get("boites") or [zone["boite"]]


def boite(img: Image.Image, conf: dict, zone: dict, marge: float = MARGE, b: list = None):
    """Convertit les coordonnées de référence en coordonnées de l'image réelle, avec marge."""
    sx = img.width / conf["ref_largeur"]
    sy = img.height / conf["ref_hauteur"]
    x0, y0, x1, y1 = b or boites_de(zone)[0]
    # marge proportionnelle à la hauteur : une zone large et basse ne déborde pas
    # sur la colonne voisine
    mx = my = (y1 - y0) * marge
    return (max(0, int((x0 - mx) * sx)), max(0, int((y0 - my) * sy)),
            min(img.width, int((x1 + mx) * sx)), min(img.height, int((y1 + my) * sy)))


def _cadre(profil: list, taille: int, attendu: int):
    """Dans un profil (nb de pixels noirs par ligne ou par colonne), trouve les deux traits
    du cadre : deux pics séparés d'environ `taille` pixels, de préférence près de la
    position attendue. Renvoie (debut, fin, force)."""
    meilleur, score_max = (None, None, -1), -1e9
    n = len(profil)
    for i in range(n):
        for j in range(i + int(taille * 0.75), min(n, i + int(taille * 1.25) + 1)):
            force = profil[i] + profil[j]
            score = force - 0.5 * abs(i - attendu)   # léger malus si loin de l'attendu
            if score > score_max:
                meilleur, score_max = (i, j, force), score
    return meilleur


def interieur_case(img: Image.Image, conf: dict, zone: dict):
    """Retrouve le cadre imprimé de la case autour de sa position attendue (le scan peut
    être décalé) et renvoie la boîte de son intérieur, sans le cadre."""
    x0, y0, x1, y1 = boite(img, conf, zone, marge=0)
    w, h = x1 - x0, y1 - y0
    # zone de recherche : la case attendue + une demi-taille de chaque côté
    # (la page est déjà recalée ; une fenêtre plus large attraperait les traits voisins)
    fx0, fy0 = max(0, x0 - w // 2), max(0, y0 - h // 2)
    fx1, fy1 = min(img.width, x1 + w // 2), min(img.height, y1 + h // 2)
    fen = img.crop((fx0, fy0, fx1, fy1))
    W, H = fen.size
    px = fen.load()
    lignes = [sum(1 for x in range(W) if px[x, y] < 128) for y in range(H)]
    colonnes = [sum(1 for y in range(H) if px[x, y] < 128) for x in range(W)]
    haut, bas, fh = _cadre(lignes, h, y0 - fy0)
    gauche, droite, fv = _cadre(colonnes, w, x0 - fx0)
    # cadre trouvé si ses traits sont assez longs (au moins 1,2 fois le côté pour 2 traits)
    if haut is None or gauche is None or fh < 1.2 * w or fv < 1.2 * h:
        dx, dy = int(w * 0.3), int(h * 0.3)
        return (x0 + dx, y0 + dy, x1 - dx, y1 - dy), False
    t = max(2, int(min(w, h) * 0.2))          # épaisseur du trait + marge de sécurité
    return (fx0 + gauche + t, fy0 + haut + t, fx0 + droite - t, fy0 + bas - t), True


def part_sombre(im: Image.Image, seuil: int = 128) -> float:
    """Proportion de pixels plus sombres que `seuil` (image en niveaux de gris),
    calculée par l'histogramme de Pillow : rapide et compatible Pillow 14."""
    h = im.convert("L").histogram()
    total = sum(h)
    return sum(h[:seuil]) / total if total else 0.0


def taux_noir(img: Image.Image, conf: dict, zone: dict) -> float:
    """Proportion de pixels sombres à l'intérieur d'une case, cadre imprimé exclu."""
    (bx0, by0, bx1, by1), _ = interieur_case(img, conf, zone)
    if bx1 <= bx0 or by1 <= by0:
        return 0.0
    return part_sombre(img.crop((bx0, by0, bx1, by1)))


def taux_encre_pale(img: Image.Image, conf: dict, zone: dict) -> float:
    """Comme `taux_noir`, sur l'image `encre` (cadre cherché sur l'image normale)."""
    encre = getattr(img, "encre", None)
    (bx0, by0, bx1, by1), _ = interieur_case(img, conf, zone)
    if encre is None or bx1 <= bx0 or by1 <= by0:
        return 0.0
    return part_sombre(encre.crop((bx0, by0, bx1, by1)), 190)


def case_cochee(img: Image.Image, conf: dict, zone: dict) -> bool:
    return taux_noir(img, conf, zone) > zone.get("seuil", SEUIL_CASE)


def resoudre_groupes(taux: dict, conf: dict, resultat: dict, incertains: list, taux_pales: dict = None):
    """Cases d'un même "groupe" (choix exclusif) : on compare les cases entre elles.

    La case la plus noire est cochée si elle l'est nettement plus que les autres
    (au moins ECART_GROUPE de plus que la 2e) et dépasse un minimum absolu ; sinon
    aucune case n'est retenue et le groupe part en validation. Quand aucune case ne ressort,
    on recommence avec les taux de l'image d'encre (`taux_pales`) : coche bleue ou peu appuyée.
    """
    groupes = {}
    for nom, z in conf["zones"].items():
        if z.get("type") == "case" and z.get("groupe"):
            groupes.setdefault(z["groupe"], []).append(nom)
    for groupe, noms in groupes.items():
        if not all(n in taux for n in noms):      # cases non lues (zone conditionnelle)
            resultat[groupe] = None
            continue
        for t in (taux, taux_pales):
            if not t:
                continue
            tries = sorted(noms, key=lambda n: t[n], reverse=True)
            premier = t[tries[0]]
            second = t[tries[1]] if len(tries) > 1 else 0.0
            net = premier >= MIN_GROUPE and premier - second >= ECART_GROUPE
            valeurs = t
            if net:
                break
        for n in noms:
            resultat[n] = net and n == tries[0]
        if net:
            resultat[groupe] = tries[0]
        else:
            resultat[groupe] = None
            incertains.append(groupe)
        detail = ", ".join(f"{n} {valeurs[n]:.3f}" for n in tries)
        print(f"  groupe {groupe}: {resultat[groupe] or 'A VERIFIER'}  ({detail})", file=sys.stderr)


_REFS = {}


def encre_ajoutee(img: Image.Image, conf: dict, zone: dict, page: int):
    """Part d'encre ajoutée dans la zone par rapport au formulaire vierge de référence
    (le texte imprimé s'annule). Renvoie None s'il n'y a pas d'image de référence."""
    ref = conf.get("references", {}).get(str(page))
    if not ref:
        return None
    if (ref, img.size) not in _REFS:
        ref_img = ImageOps.grayscale(Image.open(Path(conf.get("_dossier", ".")) / ref))
        _REFS[(ref, img.size)] = ref_img if ref_img.size == img.size else ref_img.resize(img.size)
    ajout, surface = 0.0, 0
    for b in boites_de(zone):
        x0, y0, x1, y1 = boite(img, conf, zone, marge=0, b=b)
        s = max(1, (x1 - x0) * (y1 - y0))
        ajout += s * (part_sombre(img.crop((x0, y0, x1, y1)))
                      - part_sombre(_REFS[(ref, img.size)].crop((x0, y0, x1, y1))))
        surface += s
    return ajout / max(1, surface)


_REFS_ENCRE = {}


def encre_pale(img: Image.Image, conf: dict, zone: dict, page: int):
    """Cherche l'écriture sur l'image `encre`, plus sensible que `encre_ajoutee`. L'imprimé du
    formulaire vierge, élargi de quelques points, est ignoré, ainsi que les points isolés.
    Renvoie (part de la zone couverte, niveau de gris de l'encre), ou None sans image d'encre
    ou sans référence."""
    ref = conf.get("references", {}).get(str(page))
    encre = getattr(img, "encre", None)
    if encre is None or not ref:
        return None
    import cv2
    import numpy as np
    if (ref, img.size) not in _REFS_ENCRE:
        r = Image.open(Path(conf.get("_dossier", ".")) / ref).convert("RGB")
        r = np.array(r if r.size == img.size else r.resize(img.size)).min(axis=2)
        _REFS_ENCRE[(ref, img.size)] = cv2.dilate((r < 225).astype(np.uint8), np.ones((9, 9), np.uint8))
    imprime = _REFS_ENCRE[(ref, img.size)]
    points, surface, niveaux = 0, 0, []
    for b in boites_de(zone):
        x0, y0, x1, y1 = boite(img, conf, zone, marge=0, b=b)
        z = np.array(encre.crop((x0, y0, x1, y1)))
        m = ((z < SEUIL_ENCRE) & (imprime[y0:y1, x0:x1] == 0)).astype(np.uint8)
        n, etiq, stats, _ = cv2.connectedComponentsWithStats(m, connectivity=8)
        garde = np.zeros(n, bool)
        garde[1:] = stats[1:, cv2.CC_STAT_AREA] >= 15
        m = garde[etiq]
        points += int(m.sum())
        surface += m.size
        niveaux.append(z[m])
    niveaux = np.concatenate(niveaux) if niveaux else np.array([])
    return points / max(1, surface), float(np.percentile(niveaux, 25)) if niveaux.size else 255.0


def renforcer(crop: Image.Image, niveau: float) -> Image.Image:
    """Fonce l'encre d'une zone (image `encre`) : `niveau` devient presque noir, le papier blanc."""
    bas, haut = min(niveau, 190.0), 242.0
    return crop.point([max(0, min(255, round(30 + (v - bas) * 225 / (haut - bas)))) for v in range(256)])


def signature_presente(img: Image.Image, conf: dict, zone: dict, page: int):
    """Détecte la présence d'écriture (signature) dans une zone, sans lire son contenu.
    Renvoie (signe, encre_ajoutee)."""
    ajout = encre_ajoutee(img, conf, zone, page)
    if ajout is None:   # pas de référence : toute l'encre de la zone compte
        ajout = part_sombre(img.crop(boite(img, conf, zone, marge=0)))
    pale = encre_pale(img, conf, zone, page)
    if pale and ajout <= zone.get("seuil", SEUIL_SIGNATURE):
        ajout = max(ajout, pale[0])     # signature à l'encre claire
    return ajout > zone.get("seuil", SEUIL_SIGNATURE), round(ajout, 4)


DEBUG = bool(os.environ.get("OCR_DEBUG"))   # OCR_DEBUG=1 : enregistre les zones et réponses


def _demander(image_png: bytes, consigne: str) -> str:
    requete = {
        "model": MODELE,
        "stream": False,
        "think": False,
        "keep_alive": "15m",          # garde le modèle chargé entre deux formulaires
        "options": {"temperature": 0, "num_ctx": 4096,
                    "num_predict": 120},   # un champ est court : coupe toute dérive
        "messages": [{"role": "user", "content": consigne,
                      "images": [base64.b64encode(image_png).decode()]}],
    }
    req = urllib.request.Request(OLLAMA_URL, data=json.dumps(requete).encode(),
                                 headers={"Content-Type": "application/json"})
    with urllib.request.urlopen(req, timeout=300) as r:
        message = json.load(r)["message"]
    texte = (message.get("content") or "").strip()
    # certains modèles « réfléchissent » malgré think=False et laissent content vide
    if not texte and message.get("thinking"):
        texte = message["thinking"].strip().splitlines()[-1].strip()
    return texte.strip('"«» ')


def _reponse_suspecte(texte: str) -> bool:
    """Le modèle a commenté au lieu de recopier (« Got it, let's look… », « Wait… »)."""
    import re
    if len(texte) > 100:
        return True
    return bool(re.search(r"\b(let'?s|wait|the user|the image|je vois|l'image|voici)\b",
                          texte, re.I))


def lire_zone(img: Image.Image, conf: dict, zone: dict, nom: str = "zone", niveau: float = None) -> str:
    """`niveau` : gris de l'encre si elle est pâle ; la zone est alors lue sur l'image renforcée."""
    if niveau is not None:
        img = renforcer(img.encre, niveau)
    morceaux = [img.crop(boite(img, conf, zone, b=b)) for b in boites_de(zone)]
    if len(morceaux) == 1:
        crop = morceaux[0]
    else:
        # plusieurs morceaux de ligne : empilés en une seule image, dans l'ordre de lecture
        crop = Image.new("L", (max(m.width for m in morceaux),
                               sum(m.height for m in morceaux) + 10 * (len(morceaux) - 1)), 255)
        y = 0
        for m in morceaux:
            crop.paste(m, (0, y))
            y += m.height + 10
    buf = io.BytesIO()
    crop.save(buf, format="PNG")
    if zone.get("consigne"):
        # texte imprimé ou manuscrit (ex. structure d'accueil) : consigne propre à la zone
        consigne, regles = zone["consigne"], REGLES_IMPRIME
    else:
        consigne, regles = CONSIGNES.get(zone.get("type", "texte"), CONSIGNES["texte"]), REGLES
    if zone.get("indice"):
        consigne += " Indice : " + zone["indice"] + "."
    texte = _demander(buf.getvalue(), consigne + regles)
    if not texte:
        # réponse vide : 2e essai avec la consigne la plus simple
        texte = _demander(buf.getvalue(), CONSIGNES["texte"] + regles)
    if DEBUG:
        Path("debug").mkdir(exist_ok=True)
        sur_disque = nom.replace("/", "_")
        crop.save(f"debug/{sur_disque}.png")
        Path(f"debug/{sur_disque}.txt").write_text(texte, encoding="utf-8")
    if texte and _reponse_suspecte(texte):
        texte = _demander(buf.getvalue(), CONSIGNES["texte"] + regles)
        if _reponse_suspecte(texte):
            texte = ""
    if not texte:
        return "??"                   # vide ou incohérent : à vérifier (part dans incertains)
    texte = texte.strip(" .…:;_-")    # pointillés recopiés autour du texte
    if not texte:
        return None                   # il n'y avait que des pointillés
    return None if texte.upper() == "VIDE" else texte


COMMUNES_URL = ("https://geo.api.gouv.fr/communes"
                "?fields=nom,code,codesPostaux,population,codeDepartement&format=json")
# Données de référence téléchargées (prénoms, communes) : dossier OCR_DONNEES s'il est défini
# (ex. /var/lib/ocr-don-corps/donnees), sinon à côté du script.
DONNEES = Path(os.environ.get("OCR_DONNEES") or Path(__file__).resolve().parent)
COMMUNES_CACHE = DONNEES / "communes_cache.json"
SEUIL_RESSEMBLANCE = 0.80   # ressemblance minimale (0 à 1) entre la lecture et un nom de commune
_COMMUNES = None


def _normaliser_nom(s: str) -> str:
    """'St-Étienne' -> 'saint etienne' : minuscules, sans accents ni tirets."""
    import re
    import unicodedata
    s = unicodedata.normalize("NFD", s.lower())
    s = "".join(c for c in s if unicodedata.category(c) != "Mn")
    s = re.sub(r"[-'’_.]", " ", s)
    s = re.sub(r"\bste\b", "sainte", s)
    s = re.sub(r"\bst\b", "saint", s)
    return " ".join(s.split())


def charger_communes() -> dict:
    """Liste officielle des communes (geo.api.gouv.fr), téléchargée une fois puis gardée
    en cache 90 jours à côté du script. Renvoie {nom normalisé: [communes]}."""
    global _COMMUNES
    if _COMMUNES is not None:
        return _COMMUNES
    donnees = None
    if COMMUNES_CACHE.exists() and time.time() - COMMUNES_CACHE.stat().st_mtime < 90 * 86400:
        donnees = json.loads(COMMUNES_CACHE.read_text(encoding="utf-8"))
    else:
        try:
            with urllib.request.urlopen(COMMUNES_URL, timeout=60) as r:
                donnees = json.load(r)
            COMMUNES_CACHE.write_text(json.dumps(donnees, ensure_ascii=False), encoding="utf-8")
        except Exception as e:
            print(f"  (liste des communes indisponible : {e})", file=sys.stderr)
            if COMMUNES_CACHE.exists():       # cache périmé, mieux que rien
                donnees = json.loads(COMMUNES_CACHE.read_text(encoding="utf-8"))
    _COMMUNES = {}
    for c in donnees or []:
        _COMMUNES.setdefault(_normaliser_nom(c["nom"]), []).append(c)
    return _COMMUNES


def communes_ressemblantes(lu: str, n: int = 5) -> list:
    """Communes dont le nom ressemble à la lecture (erreur d'une ou deux lettres :
    'Pointers' -> 'Poitiers'). Triées par ressemblance, puis par population."""
    import difflib
    index = charger_communes()
    if not index:
        return []
    cle = _normaliser_nom(lu)
    proches = difflib.get_close_matches(cle, index.keys(), n=10, cutoff=SEUIL_RESSEMBLANCE)
    res = []
    for nom in proches:
        ratio = difflib.SequenceMatcher(None, cle, nom).ratio()
        for c in index[nom]:
            res.append({"nom": c["nom"], "insee": c["code"],
                        "code_postal": (c.get("codesPostaux") or [None])[0],
                        "departement": c.get("codeDepartement"),
                        "population": c.get("population") or 0,
                        "ressemblance": round(ratio, 3)})
    res.sort(key=lambda c: (-round(c["ressemblance"], 2), -c["population"]))
    return res[:n]


def verifier_commune(lu: str) -> dict:
    """Vérifie un nom de commune lu à la main.

    1. Géocodeur de l'IGN (Géoplateforme) : accepte si le score est bon et sans homonyme.
    2. Sinon, comparaison orthographique avec la liste officielle des communes, pour
       rattraper une lettre mal lue ('Pointers' -> 'Poitiers'). La commune proposée est
       acceptée si elle ressemble nettement plus que les autres ou si, à ressemblance
       égale, elle est au moins 10 fois plus peuplée (cas des grandes villes).
    "sur" vaut False en cas de doute ; les candidats restent pour la validation.
    """
    info = {"lu": lu, "propose": None, "insee": None, "code_postal": None,
            "score": 0.0, "candidats": [], "sur": False}
    if not lu or "??" in lu:
        return info
    params = urllib.parse.urlencode({"q": lu, "type": "municipality", "limit": 5})
    try:
        with urllib.request.urlopen(f"{GEOCODAGE_URL}?{params}", timeout=10) as r:
            features = json.load(r).get("features", [])
    except Exception as e:  # réseau indisponible : on tente la comparaison locale
        info["erreur"] = str(e)
        features = []
    for f in features:
        p = f["properties"]
        info["candidats"].append({"nom": p.get("name") or p.get("city"),
                                  "insee": p.get("citycode"),
                                  "code_postal": p.get("postcode"),
                                  "score": round(p.get("score", 0), 3)})
    if info["candidats"]:
        meilleur = info["candidats"][0]
        info.update(propose=meilleur["nom"], insee=meilleur["insee"],
                    code_postal=meilleur["code_postal"], score=meilleur["score"])
        homonyme = any(c["insee"] != meilleur["insee"]
                       and meilleur["score"] - c["score"] < ECART_HOMONYMES
                       for c in info["candidats"][1:])
        info["sur"] = meilleur["score"] >= SEUIL_COMMUNE and not homonyme
        # nom identique à la lecture (aux accents près) : inutile d'aller plus loin
        if info["sur"] or _normaliser_nom(meilleur["nom"] or "") == _normaliser_nom(lu):
            return info

    # 2. comparaison orthographique avec la liste des communes
    proches = communes_ressemblantes(lu)
    if not proches:
        return info
    info["ressemblantes"] = proches
    m = proches[0]
    autres = [c for c in proches[1:] if c["insee"] != m["insee"]]
    net = not autres or (m["ressemblance"] - autres[0]["ressemblance"] >= 0.05
                         or m["population"] >= 10 * max(1, autres[0]["population"]))
    if net:
        info.update(propose=m["nom"], insee=m["insee"], code_postal=m["code_postal"],
                    score=m["ressemblance"], sur=True, methode="ressemblance",
                    correction=f"{lu} -> {m['nom']} (ressemblance {m['ressemblance']})")
    return info


def _propre(v):
    return v if v and "??" not in v else ""


_CONFUSIONS_CHIFFRES = str.maketrans({"O": "0", "o": "0", "Q": "0", "D": "0",
                                      "I": "1", "l": "1", "i": "1", "|": "1",
                                      "Z": "2", "z": "2", "S": "5", "s": "5",
                                      "B": "8", "G": "6", "b": "6"})


def normaliser_cp(cp: str):
    """Nettoie un code postal lu : espaces, points, lettres confondues avec des chiffres.
    Renvoie (code_normalise, valide)."""
    if not cp:
        return "", False
    c = "".join(ch for ch in cp if ch not in " .-_").translate(_CONFUSIONS_CHIFFRES)
    return c, len(c) == 5 and c.isdigit()


def _geocoder(params: dict) -> list:
    url = f"{GEOCODAGE_URL}?{urllib.parse.urlencode(params)}"
    with urllib.request.urlopen(url, timeout=10) as r:
        features = json.load(r).get("features", [])
    candidats = []
    for f in features:
        p = f["properties"]
        candidats.append({
            "libelle": p.get("label"),
            "rue": p.get("name") if p.get("type") in ("housenumber", "street", "locality") else None,
            "code_postal": p.get("postcode"),
            "ville": p.get("city"),
            "insee": p.get("citycode"),
            "niveau": p.get("type"),          # housenumber, street, locality, municipality
            "score": round(p.get("score", 0), 3),
        })
    return candidats


def _ressemblance(a: str, b: str) -> float:
    import difflib
    a, b = _normaliser_nom(a or ""), _normaliser_nom(b or "")
    if not a or not b:
        return 0.0
    return difflib.SequenceMatcher(None, a, b).ratio()


def _accord_cp(lu: str, officiel: str) -> float:
    """Part des chiffres identiques, position par position (75O02 lu / 75002 : 1.0 après nettoyage)."""
    if not lu or not officiel or len(lu) != len(officiel):
        return 0.0
    return sum(x == y for x, y in zip(lu, officiel)) / len(officiel)


def verifier_adresse(rue: str, cp: str, ville: str) -> dict:
    """Vérifie l'ensemble rue + code postal + ville dans la Base Adresse Nationale (IGN),
    en donnant le même poids aux trois éléments.

    Plusieurs recherches sont faites (les trois éléments ensemble, rue + ville, rue + code
    postal, et rue limitée au code postal lu), puis chaque adresse candidate est notée sur
    son accord avec CHACUN des éléments lus :
        rue 40 %, code postal 30 %, ville 30 %  (recalculé sur les éléments présents).
    Ainsi une erreur de lecture sur un seul élément est corrigée par les deux autres,
    quel que soit cet élément. L'adresse est acceptée si son accord est bon et qu'aucune
    autre adresse n'est presque aussi bonne."""
    rue, cp, ville = _propre(rue), _propre(cp), _propre(ville)
    cp_norm, cp_valide = normaliser_cp(cp)
    info = {"lu": {"rue": rue or None, "code_postal": cp or None, "ville": ville or None},
            "code_postal_normalise": cp_norm or None, "propose": None, "accord": 0.0,
            "score": 0.0, "niveau": None, "ecarts": [], "candidats": [], "sur": False}
    base = {"limit": 5, "autocomplete": 0}
    requetes = []
    if rue:
        requetes.append({"q": " ".join(x for x in (rue, cp_norm or cp, ville) if x)})
        if ville:
            requetes.append({"q": f"{rue} {ville}"})
        if cp_valide:
            requetes.append({"q": f"{rue} {cp_norm}"})
            requetes.append({"q": rue, "postcode": cp_norm})
    else:
        if ville:
            requetes.append({"q": " ".join(x for x in (ville, cp_norm) if x), "type": "municipality"})
        if cp_valide:
            requetes.append({"q": ville or cp_norm, "postcode": cp_norm, "type": "municipality"})
    if not requetes:
        return info
    vus, candidats = set(), []
    try:
        for r in requetes:
            for c in _geocoder(dict(base, **r)):
                cle = (c["rue"], c["code_postal"], c["insee"])
                if cle not in vus:
                    vus.add(cle)
                    candidats.append(c)
    except Exception as e:
        info["erreur"] = str(e)
        if not candidats:
            return info
    if not candidats:
        return info
    poids = {"rue": 0.4 if rue else 0, "cp": 0.3 if cp else 0, "ville": 0.3 if ville else 0}
    total = sum(poids.values()) or 1
    for c in candidats:
        c["accord_rue"] = round(_ressemblance(rue, c["rue"]), 3) if rue else None
        c["accord_cp"] = round(_accord_cp(cp_norm, c["code_postal"]), 3) if cp else None
        c["accord_ville"] = round(_ressemblance(ville, c["ville"]), 3) if ville else None
        c["accord"] = round((poids["rue"] * (c["accord_rue"] or 0) + poids["cp"] * (c["accord_cp"] or 0)
                             + poids["ville"] * (c["accord_ville"] or 0)) / total, 3)
    candidats.sort(key=lambda c: (-c["accord"], -c["score"]))
    info["candidats"] = candidats[:5]
    m = candidats[0]
    info.update(propose={"rue": m["rue"], "code_postal": m["code_postal"],
                         "ville": m["ville"], "insee": m["insee"]},
                accord=m["accord"], score=m["score"], niveau=m["niveau"])
    # écarts entre la lecture et l'adresse officielle, pour l'écran de validation
    if cp and m["code_postal"] and cp_norm != m["code_postal"]:
        info["ecarts"].append(f"code postal lu {cp} -> {m['code_postal']}")
    elif cp and cp != cp_norm:
        info["ecarts"].append(f"code postal nettoyé {cp} -> {cp_norm}")
    if ville and m["ville"] and _normaliser_nom(ville) != _normaliser_nom(m["ville"]):
        info["ecarts"].append(f"ville lue {ville} -> {m['ville']}")
    if rue and m["rue"] is None:
        info["ecarts"].append("voie introuvable, seule la commune a été reconnue")
    elif rue and m["accord_rue"] is not None and m["accord_rue"] < 0.9:
        info["ecarts"].append(f"voie lue {rue} -> {m['rue']}")
    rival = next((c for c in candidats[1:]
                  if (c["rue"], c["insee"]) != (m["rue"], m["insee"])), None)
    ambigu = rival is not None and m["accord"] - rival["accord"] < 0.05
    if ambigu:
        info["ecarts"].append(f"autre adresse presque aussi probable : {rival['libelle']}")
    niveau_ok = m["niveau"] in ("housenumber", "street", "locality") if rue else True
    info["sur"] = m["accord"] >= SEUIL_ADRESSE and niveau_ok and not ambigu
    return info


def formater_telephone(v: str):
    """'0612345678', '06.12.34.56.78', '+33 6 12…' -> '06 12 34 56 78'. Renvoie (valeur, ok)."""
    c = "".join(ch for ch in v if ch not in " .-_/()").translate(_CONFUSIONS_CHIFFRES)
    if c.startswith("+33"):
        c = "0" + c[3:]
    elif c.startswith("0033"):
        c = "0" + c[4:]
    if len(c) == 10 and c.isdigit() and c.startswith("0"):
        return " ".join(c[i:i + 2] for i in range(0, 10, 2)), True
    return v, False


def appliquer_formats(conf: dict, resultat: dict, incertains: list):
    """Mise en forme finale des valeurs selon l'option "format" de chaque zone."""
    for nom, z in conf["zones"].items():
        v = resultat.get(nom)
        if not isinstance(v, str) or not v or "??" in v:
            continue
        fmt = z.get("format")
        if fmt == "telephone":
            resultat[nom], ok = formater_telephone(v)
            if not ok and nom not in incertains:
                incertains.append(nom)       # pas 10 chiffres : numéro à vérifier
        elif fmt == "majuscules":
            resultat[nom] = v.upper()
        prefixe = z.get("prefixe")
        if prefixe:
            # préfixe imprimé sur le formulaire (ex. "37#") : on le retire s'il a été
            # recopié par le modèle, puis on l'ajoute devant le numéro manuscrit
            v = resultat[nom].replace(" ", "")
            if v.startswith(prefixe):
                v = v[len(prefixe):]
            resultat[nom] = prefixe + v.lstrip("#")


def normaliser_date(v: str, annee_courante: int = None):
    """Met une date lue au format JJ/MM/AAAA.
    - séparateurs . - espace -> / ; jour et mois sur 2 chiffres (1/3/1941 -> 01/03/1941) ;
    - année sur 2 chiffres complétée : 20AA si ce n'est pas dans le futur, sinon 19AA
      (12/03/41 -> 12/03/1941 ; 05/01/24 -> 05/01/2024).
    Renvoie (date, notes, valide) ; notes signale ce qui a été complété."""
    import datetime
    import re
    annee_courante = annee_courante or time.localtime().tm_year
    m = re.fullmatch(r"\s*(\d{1,2})\s*[/.\- ]\s*(\d{1,2})\s*[/.\- ]\s*(\d{2}|\d{4})\s*", v or "")
    if not m:
        m8 = re.fullmatch(r"\s*(\d{2})(\d{2})(\d{4}|\d{2})\s*", v or "")   # 12031941 ou 120341
        if not m8:
            return v, [f"date non reconnue : {v}"], False
        m = m8
    j, mo, a = m.group(1), m.group(2), m.group(3)
    notes = []
    if len(a) == 2:
        siecle = 2000 if 2000 + int(a) <= annee_courante else 1900
        notes.append(f"année complétée : {a} -> {siecle + int(a)}, à vérifier")
        a = str(siecle + int(a))
    date = f"{int(j):02d}/{int(mo):02d}/{a}"
    try:
        datetime.date(int(a), int(mo), int(j))
    except ValueError:
        return date, notes + [f"date impossible : {date}"], False
    if date != (v or "").strip() and not notes:
        notes.append(f"mise au format JJ/MM/AAAA : {v.strip()} -> {date}")
    return date, notes, True


def normaliser_dates(conf: dict, resultat: dict, incertains: list, verifications: dict):
    """Zones de type "date" : format JJ/MM/AAAA ; une année complétée ou une date
    impossible est signalée (à vérifier)."""
    import re
    for nom, z in conf["zones"].items():
        v = resultat.get(nom)
        if z.get("type") != "date" or not isinstance(v, str) or not v:
            continue
        if not re.search(r"\d", v) and "??" not in v:
            # aucun chiffre : seuls les « / » imprimés ont été lus -> date vide
            resultat[nom] = None
            if nom in incertains:
                incertains.remove(nom)
            continue
        if "??" in v:
            continue
        date, notes, valide = normaliser_date(v)
        resultat[nom] = date
        if notes:
            verifications.setdefault(nom, {}).setdefault("notes", []).extend(notes)
        if (not valide or any("complétée" in n for n in notes)) and nom not in incertains:
            incertains.append(nom)


def prefixe_masque(masque: str) -> str:
    """'37#AAAA-NNNNN' -> '37#' : partie fixe avant le premier A ou N."""
    import re
    m = re.match(r"^[^AN]*", masque)
    return m.group(0) if m else ""


def regler_masque_carte(conf: dict, masque: str):
    """Applique un format de numéro de carte (réglage CiviCRM) aux zones de numéro de carte
    (celles qui ont "annee_selon", "prefixe" ou "masque") :
    A = chiffre de l'année, N = chiffre du numéro, tout autre caractère est fixe."""
    if not masque or not any(c in masque for c in "AN"):
        return
    prefixe = prefixe_masque(masque)
    for z in conf["zones"].values():
        if any(k in z for k in ("annee_selon", "prefixe", "masque")):
            z["masque"] = masque
            z["prefixe"] = prefixe
            z["chiffres_numero"] = masque.count("N")
            z["indice"] = (f"numéro de carte au format {masque} (A = chiffre de l'année, "
                           f"N = chiffre du numéro)" +
                           (f" ; le début {prefixe} peut être imprimé : ne le recopie pas"
                            if prefixe else ""))


def _appliquer_masque(masque: str, reste: str, info: dict):
    """Range les chiffres lus dans le masque. Complète le numéro par des zéros à gauche
    s'il en manque. Renvoie l'année (si le masque a AAAA) ou None."""
    import re
    chiffres = re.sub(r"\D", "", reste)
    n_a, n_n = masque.count("A"), masque.count("N")
    if len(chiffres) <= n_a:
        info["ecarts"].append(f"numéro incomplet pour le format {masque}")
        return None
    if len(chiffres) > n_a + n_n:
        info["ecarts"].append(f"{len(chiffres) - n_a} chiffres pour le numéro au lieu de {n_n} "
                              f"(format {masque})")
        return None
    annee, suite = chiffres[:n_a], chiffres[n_a:]
    if len(suite) < n_n:
        info["note"] = f"numéro complété par des zéros : {suite} -> {suite.zfill(n_n)}"
        suite = suite.zfill(n_n)
    ia, isu, sortie = iter(annee), iter(suite), []
    for c in masque:
        sortie.append(next(ia) if c == "A" else next(isu) if c == "N" else c)
    info["numero"] = "".join(sortie)
    return int(annee) if n_a == 4 else None


def _controler_annee(z: dict, resultat: dict, annee: int, info: dict):
    import re
    if not 1950 <= annee <= time.localtime().tm_year:
        info["ecarts"].append(f"année {annee} improbable")
    date_ref = resultat.get(z.get("annee_selon"))
    a_ref = re.search(r"(\d{4})\s*$", date_ref) if isinstance(date_ref, str) else None
    if a_ref:
        info["annee_date"] = int(a_ref.group(1))
        if abs(int(a_ref.group(1)) - annee) > z.get("tolerance_annee", 1):
            info["ecarts"].append(f"année du numéro {annee} différente de l'année de "
                                  f"{z['annee_selon']} ({a_ref.group(1)})")


def controler_annee_carte(conf: dict, resultat: dict, incertains: list, verifications: dict):
    """Numéro de carte dont les 4 premiers chiffres (après le préfixe) sont l'année
    d'inscription : extrait l'année, vérifie qu'elle est plausible et qu'elle concorde
    avec la date indiquée par l'option "annee_selon" (ex. date d'acceptation du don)."""
    import re
    for nom, z in conf["zones"].items():
        if "annee_selon" not in z and "masque" not in z:
            continue
        v = resultat.get(nom)
        if not isinstance(v, str) or not v:
            continue
        prefixe = z.get("prefixe", "")
        reste = v[len(prefixe):] if v.startswith(prefixe) else v
        info = {"lu": v, "numero": None, "annee": None, "ecarts": []}
        verifications[nom] = info
        if z.get("masque"):
            annee = _appliquer_masque(z["masque"], reste, info)
            if info["numero"]:
                resultat[nom] = info["numero"]
            if annee is not None:
                info["annee"] = annee
                resultat[z.get("champ_annee", nom + "_annee")] = annee
                _controler_annee(z, resultat, annee, info)
            if info["ecarts"] and nom not in incertains:
                incertains.append(nom)
            continue
        # format attendu : <préfixe>AAAA-NNNN (le tiret peut manquer à la lecture)
        m = re.match(r"^(\d{4})\s*[-–_.]?\s*(\d+)$", reste)
        if not m:
            info["ecarts"].append("le numéro ne suit pas le format AAAA-NNNNN après le préfixe")
        else:
            annee = int(m.group(1))
            suite = m.group(2)
            n = z.get("chiffres_numero")
            if n:
                if len(suite) > n:
                    info["ecarts"].append(f"{len(suite)} chiffres après l'année au lieu de {n}")
                elif len(suite) < n:
                    info["note"] = f"numéro complété par des zéros : {suite} -> {suite.zfill(n)}"
                    suite = suite.zfill(n)
            resultat[nom] = info["numero"] = f"{prefixe}{m.group(1)}-{suite}"
            info["annee"] = annee
            resultat[z.get("champ_annee", nom + "_annee")] = annee
            if not 1950 <= annee <= time.localtime().tm_year:
                info["ecarts"].append(f"année {annee} improbable")
            date_ref = resultat.get(z["annee_selon"])
            a_ref = re.search(r"(\d{4})\s*$", date_ref) if isinstance(date_ref, str) else None
            if a_ref:
                info["annee_date"] = int(a_ref.group(1))
                if abs(int(a_ref.group(1)) - annee) > z.get("tolerance_annee", 1):
                    info["ecarts"].append(
                        f"année du numéro {annee} différente de l'année de {z['annee_selon']} "
                        f"({a_ref.group(1)})")
        if info["ecarts"] and nom not in incertains:
            incertains.append(nom)


# ---------------------------------------------------------------------------
# Prénoms : plausibilité d'après le fichier des prénoms de l'Insee
# ---------------------------------------------------------------------------
PRENOMS_FICHIER = DONNEES / "prenoms.csv"   # fichier national Insee (csv ou zip)
# Fichier national de l'Insee (édition 2026, prénoms 1900-2025). À la parution d'une nouvelle
# édition, mettre à jour l'adresse depuis https://www.insee.fr/fr/statistiques (« Fichier des prénoms »).
PRENOMS_URL = "https://www.insee.fr/fr/statistiques/fichier/8595130/prenoms-2025-nat_csv.zip"
SEUIL_PRENOM = 0.80     # ressemblance minimale pour proposer une correction
_PRENOMS = None


def _norm_prenom(s: str) -> str:
    import unicodedata
    s = unicodedata.normalize("NFD", s.upper())
    return "".join(c for c in s if unicodedata.category(c) != "Mn").strip()


def charger_prenoms() -> dict:
    """{PRENOM sans accents: {"F": effectif, "M": effectif, "forme": "Prénom"}}
    à partir du fichier national des prénoms de l'Insee (naissances depuis 1900).
    Les noms de colonnes changent selon les éditions : on les détecte."""
    global _PRENOMS
    if _PRENOMS is not None:
        return _PRENOMS
    _PRENOMS = {}
    chemins = [PRENOMS_FICHIER, PRENOMS_FICHIER.with_suffix(".zip")]
    chemin = next((c for c in chemins if c.exists()), None)
    if not chemin:
        print(f"  (fichier des prénoms absent : {PRENOMS_FICHIER.name})", file=sys.stderr)
        return _PRENOMS
    import csv
    import zipfile
    if chemin.suffix == ".zip":
        with zipfile.ZipFile(chemin) as z:
            nom = next(n for n in z.namelist() if n.lower().endswith(".csv"))
            texte = z.read(nom).decode("utf-8", errors="replace")
    else:
        texte = chemin.read_text(encoding="utf-8", errors="replace")
    lignes = texte.splitlines()
    sep = ";" if lignes[0].count(";") >= lignes[0].count(",") else ","
    lecteur = csv.reader(lignes, delimiter=sep)
    entete = [h.strip().lower() for h in next(lecteur)]

    def col(*mots):
        return next((i for i, h in enumerate(entete) if any(m in h for m in mots)), None)

    i_pre, i_sexe = col("preusuel", "prenom", "prénom"), col("sexe")
    i_nb = col("nombre", "valeur", "effectif", "obs_value")
    for row in lecteur:
        try:
            p = row[i_pre].strip()
            n = int(float(row[i_nb]))
        except (IndexError, ValueError, TypeError):
            continue
        if not p or p.startswith("_"):          # _PRENOMS_RARES
            continue
        sexe = "F" if row[i_sexe].strip().upper() in ("2", "F", "FEMININ", "FÉMININ") else "M"
        e = _PRENOMS.setdefault(_norm_prenom(p), {"F": 0, "M": 0, "forme": p.title()})
        e[sexe] += n
    return _PRENOMS


def verifier_prenom(prenom: str, genre: str = None) -> dict:
    """Vérifie chaque prénom (composés et multiples acceptés : 'Jean-Pierre Marie').
    Un prénom inconnu est rapproché du prénom existant le plus ressemblant ; il est
    corrigé si un candidat ressort nettement. Si le genre coché ('femme'/'homme') est
    connu, signale un prénom porté à plus de 95 % par l'autre sexe."""
    import difflib
    import re
    info = {"lu": prenom, "propose": prenom, "ecarts": [], "corrections": [], "sur": True}
    table = charger_prenoms()
    if not table or not prenom or "??" in prenom:
        info["sur"] = bool(table) and bool(prenom) and "??" not in (prenom or "")
        return info
    morceaux = re.split(r"([ \-])", prenom.strip())
    sortie, premier_genre = [], None
    for m in morceaux:
        if m in (" ", "-", ""):
            sortie.append(m)
            continue
        cle = _norm_prenom(m)
        e = table.get(cle)
        if not e:
            # prénoms courts : une lettre fausse pèse plus lourd (JEAM/JEAN = 0,75)
            seuil = SEUIL_PRENOM - 0.05 if len(cle) <= 5 else SEUIL_PRENOM
            proches = difflib.get_close_matches(cle, table.keys(), n=5, cutoff=seuil)
            cand = sorted(proches, key=lambda k: (-round(difflib.SequenceMatcher(None, cle, k).ratio(), 2),
                                                  -(table[k]["F"] + table[k]["M"])))
            if cand:
                tot = lambda k: table[k]["F"] + table[k]["M"]
                r1 = difflib.SequenceMatcher(None, cle, cand[0]).ratio()
                r2 = difflib.SequenceMatcher(None, cle, cand[1]).ratio() if len(cand) > 1 else 0
                net = len(cand) == 1 or r1 - r2 >= 0.05 or tot(cand[0]) >= 10 * max(1, tot(cand[1]))
                info["candidats_" + m] = [table[k]["forme"] for k in cand]
                if net:
                    e = table[cand[0]]
                    info["corrections"].append(f"{m} -> {e['forme']}")
                    m = e["forme"]
                else:
                    info["ecarts"].append(f"prénom « {m} » inconnu, plusieurs proches possibles")
                    info["sur"] = False
            else:
                info["ecarts"].append(f"prénom « {m} » inconnu du fichier de l'Insee")
                info["sur"] = False
        if e:
            m = e["forme"]              # orthographe de l'Insee, avec accents (Genevieve -> Geneviève)
            if premier_genre is None:
                premier_genre = e
        sortie.append(m)
    info["propose"] = "".join(sortie)
    # cohérence avec la case de genre cochée (sur le premier prénom)
    if genre in ("femme", "homme") and premier_genre:
        total = premier_genre["F"] + premier_genre["M"]
        part_f = premier_genre["F"] / total if total else 0.5
        if (genre == "homme" and part_f > 0.95) or (genre == "femme" and part_f < 0.05):
            info["ecarts"].append(f"prénom surtout {'féminin' if part_f > 0.5 else 'masculin'} "
                                  f"mais case « {genre} » cochée")
            info["sur"] = False
    return info


def separer_nom_prenom(v: str):
    """'DUPONT Marie Claire' -> ('DUPONT', 'Marie Claire') : les mots en majuscules du début
    forment le nom, la suite le prénom. Sans majuscules nettes : dernier mot = prénom."""
    mots = v.split()
    i = 0
    while i < len(mots) and mots[i].isupper() and len(mots[i]) > 1:
        i += 1
    if 0 < i < len(mots):
        return " ".join(mots[:i]), " ".join(mots[i:])
    if len(mots) >= 2:
        return " ".join(mots[:-1]), mots[-1]
    return v, None


def controler_prenoms(conf: dict, resultat: dict, incertains: list, verifications: dict):
    """Zones marquées "prenom": true, ou "nom_prenom": {...} (ligne « NOM Prénom » à séparer)."""
    for nom, z in conf["zones"].items():
        v = resultat.get(nom)
        if not isinstance(v, str) or not v or "??" in v:
            continue
        cible = nom
        if z.get("nom_prenom"):
            champs = z["nom_prenom"]
            n, p = separer_nom_prenom(v)
            resultat[champs["nom"]] = n
            resultat[champs["prenom"]] = p
            cible = champs["prenom"]
            if not p:
                incertains.append(nom)
                continue
        elif not z.get("prenom"):
            continue
        genre = None
        if z.get("genre_selon"):
            g = resultat.get(z["genre_selon"]) or ""
            genre = "femme" if g.endswith("femme") else "homme" if g.endswith("homme") else None
        info = verifier_prenom(resultat[cible], genre)
        verifications[cible] = info
        resultat[cible] = info["propose"]
        if not info["sur"] and cible not in incertains:
            incertains.append(cible)


# ---------------------------------------------------------------------------
# Courriels : format, domaine, concordance avec le nom et le prénom
# ---------------------------------------------------------------------------
DOMAINES_COURANTS = [
    "gmail.com", "orange.fr", "wanadoo.fr", "free.fr", "sfr.fr", "neuf.fr", "laposte.net",
    "hotmail.fr", "hotmail.com", "outlook.fr", "outlook.com", "live.fr", "yahoo.fr",
    "yahoo.com", "icloud.com", "me.com", "aol.com", "bbox.fr", "numericable.fr", "club-internet.fr",
    "univ-tours.fr", "chu-tours.fr",
]


def normaliser_courriel(v: str):
    """Nettoie une adresse lue : minuscules, sans espaces, (at)/arobase -> @, virgule -> point,
    domaine courant mal orthographié corrigé (gmial.com -> gmail.com). Renvoie (adresse, notes)."""
    import difflib
    import re
    notes = []
    a = v.strip().lower().replace(" ", "")
    a = re.sub(r"\(at\)|\[at\]|arobase", "@", a)
    a = a.replace(",", ".").replace("..", ".").strip(".")
    if "@" not in a:
        for d in sorted(DOMAINES_COURANTS, key=len, reverse=True):
            if a.endswith(d) and len(a) > len(d) + 1:
                a = a[:-len(d)].rstrip(".") + "@" + d
                notes.append("@ manquant ajouté")
                break
    if a.count("@") == 1:
        local, dom = a.split("@")
        if dom not in DOMAINES_COURANTS:
            proche = difflib.get_close_matches(dom, DOMAINES_COURANTS, n=1, cutoff=0.85)
            if proche:
                notes.append(f"domaine corrigé : {dom} -> {proche[0]}")
                dom = proche[0]
        a = f"{local}@{dom}"
    return a, notes


def _jetons(s: str) -> list:
    """'Jean-Pierre DE LA TOUR' -> ['jean', 'pierre', 'tour'] (mots de 3 lettres et plus)."""
    import re
    import unicodedata
    s = unicodedata.normalize("NFD", s or "")
    s = "".join(c for c in s if unicodedata.category(c) != "Mn").lower()
    return [m for m in re.split(r"[^a-z]+", s) if len(m) >= 3]


def concordance_courriel(local: str, nom: str, prenom: str) -> dict:
    """Compare la partie avant @ avec le nom et le prénom.
    - « concorde » : le nom et/ou le prénom y figurent exactement (ou initiale + nom) ;
    - « proche » : un élément y figure presque (jean.dupomt pour DUPONT) : probablement
      une lettre mal lue, dans le courriel ou dans le nom -> à vérifier ;
    - « sans rapport » : adresse sans lien visible avec la personne (fréquent, pas une erreur)."""
    import difflib
    import re
    compact = re.sub(r"[^a-z]", "", local.lower())
    noms, prenoms = _jetons(nom), _jetons(prenom)
    trouves = [j for j in noms + prenoms if j in compact]
    if not trouves and prenoms and noms and any(p[0] + n in compact for p in prenoms for n in noms):
        trouves = ["initiale + nom"]
    proches = []
    for j in noms + prenoms:
        if j in compact:
            continue
        meilleur = 0.0
        for L in (len(j) - 1, len(j), len(j) + 1):
            for i in range(0, max(1, len(compact) - L + 1)):
                meilleur = max(meilleur, difflib.SequenceMatcher(None, compact[i:i + L], j).ratio())
        seuil = 0.75 if len(j) <= 5 else 0.8     # noms courts : une lettre pèse plus lourd
        if seuil <= meilleur < 1:
            proches.append(f"{j} ({meilleur:.2f})")
    if proches:
        return {"etat": "proche", "elements": trouves + ["presque : " + ", ".join(proches)]}
    if trouves:
        return {"etat": "concorde", "elements": trouves}
    return {"etat": "sans rapport", "elements": []}


def controler_courriels(conf: dict, resultat: dict, incertains: list, verifications: dict):
    """Zones de type "courriel" : format valide, domaine, et concordance avec les champs
    indiqués par l'option "comparer_avec": {"nom": ..., "prenom": ...}."""
    import re
    for nom, z in conf["zones"].items():
        if z.get("type") != "courriel":
            continue
        v = resultat.get(nom)
        if not isinstance(v, str) or not v or "??" in v:
            continue
        adresse, notes = normaliser_courriel(v)
        info = {"lu": v, "propose": adresse, "notes": notes, "ecarts": []}
        if not re.fullmatch(r"[a-z0-9._%+\-]+@[a-z0-9\-]+(\.[a-z0-9\-]+)*\.[a-z]{2,}", adresse):
            info["ecarts"].append("adresse mal formée")
        else:
            cmp = z.get("comparer_avec")
            if cmp:
                c = concordance_courriel(adresse.split("@")[0], resultat.get(cmp.get("nom")) or "",
                                         resultat.get(cmp.get("prenom")) or "")
                info["concordance"] = c
                if c["etat"] == "proche":
                    info["ecarts"].append("courriel presque identique au nom/prénom : "
                                          "lettre mal lue ? " + "; ".join(c["elements"]))
        resultat[nom] = adresse
        verifications[nom] = info
        if info["ecarts"] and nom not in incertains:
            incertains.append(nom)


# ---------------------------------------------------------------------------
# Identification : quel modèle de formulaire, quelle page
# ---------------------------------------------------------------------------
_DESCRIPTEURS = {}


def _orb(img_gris):
    """Points caractéristiques d'une page, à 1000 px (rapide et suffisant pour comparer)."""
    import cv2
    import numpy as np
    a = np.array(img_gris)
    f = 1000 / max(a.shape)
    petit = cv2.resize(a, None, fx=f, fy=f, interpolation=cv2.INTER_AREA)
    return cv2.ORB_create(3000).detectAndCompute(petit, None)


def ressemblance_page(scan: Image.Image, ref_path: str) -> int:
    """Nombre de points communs, cohérents géométriquement, entre une page scannée et une
    page de référence. Élevé (centaines) = même page ; faible (dizaines) = page différente."""
    import cv2
    import numpy as np
    if ref_path not in _DESCRIPTEURS:
        _DESCRIPTEURS[ref_path] = _orb(ImageOps.grayscale(Image.open(ref_path)))
    k1, d1 = _DESCRIPTEURS[ref_path]
    k2, d2 = _orb(scan)
    if d1 is None or d2 is None:
        return 0
    paires = cv2.BFMatcher(cv2.NORM_HAMMING).knnMatch(d2, d1, k=2)
    bons = [m for m, n in (p for p in paires if len(p) == 2) if m.distance < 0.75 * n.distance]
    if len(bons) < 4:
        return 0
    src = np.float32([k2[m.queryIdx].pt for m in bons])
    dst = np.float32([k1[m.trainIdx].pt for m in bons])
    _, masque = cv2.estimateAffinePartial2D(src, dst, method=cv2.RANSAC, ransacReprojThreshold=4.0)
    return int(masque.sum()) if masque is not None else 0


def identifier(pdf: str, confs: list):
    """Reconnaît le modèle de formulaire et l'ordre des pages du document scanné.

    Chaque page du scan est comparée à toutes les images de référence de tous les modèles
    et attribuée à la plus ressemblante. Une même image peut servir à plusieurs modèles
    (ex. la notice RGPD jointe aux deux versions du formulaire). Le modèle retenu est celui
    qui reconnaît le plus de pages (à égalité : le plus de points communs).
    Renvoie (conf, rapport) ; la conf porte "_pages_scan" = {page du modèle: page du scan}."""
    nb = nombre_pages(pdf)
    refs = {}                                   # chemin -> [(modèle, page)]
    for i, c in enumerate(confs):
        for page, ref in c.get("references", {}).items():
            chemin = str((Path(c.get("_dossier", ".")) / ref).resolve())
            refs.setdefault(chemin, []).append((i, int(page)))
    attribution, rapport = {}, {"pages": {}}
    for s in range(1, nb + 1):
        scan = page_en_image(pdf, s)
        scores = sorted(((ressemblance_page(scan, ch), ch) for ch in refs), reverse=True)
        meilleur, chemin = scores[0] if scores else (0, None)
        second = scores[1][0] if len(scores) > 1 else 0
        if meilleur < MIN_POINTS_ALIGNEMENT:
            rapport["pages"][s] = {"modele": None, "points": meilleur}
            print(f"  page {s} du scan : non reconnue ({meilleur} points)", file=sys.stderr)
            continue
        nette = meilleur >= 1.5 * max(1, second)
        attribution[s] = (chemin, meilleur)
        noms = ", ".join(f"{confs[i].get('nom', i + 1)} p.{p}" for i, p in refs[chemin])
        rapport["pages"][s] = {"reference": Path(chemin).name, "modeles": noms,
                               "points": meilleur, "suivant": second, "nette": nette}
        print(f"  page {s} du scan : {noms} ({meilleur} points, suivant {second})"
              f"{'' if nette else '  AMBIGU'}", file=sys.stderr)
    if not attribution:
        if len(confs) == 1:
            # un seul modèle proposé : on l'applique page à page, mais tout sera à vérifier
            print("  AUCUNE page reconnue : le modèle est appliqué tel quel (pages dans l'ordre), "
                  "résultat à vérifier", file=sys.stderr)
            conf = dict(confs[0])
            conf["_pages_scan"] = {p: p for p in range(1, nb + 1)}
            rapport.update(modele=conf.get("nom"), pages_scan={str(p): p for p in range(1, nb + 1)},
                           pages_hors_modele=[], fiable=False)
            return conf, rapport
        raise SystemExit("Aucune page du document ne correspond à un modèle connu.")
    votes = {}
    for chemin, pts in attribution.values():
        for i in {i for i, _ in refs[chemin]}:
            n, total = votes.get(i, (0, 0))
            votes[i] = (n + 1, total + pts)
    choisi = max(votes, key=lambda i: votes[i])
    conf = dict(confs[choisi])
    pages_scan = {}
    for s, (chemin, pts) in sorted(attribution.items()):
        for i, page in refs[chemin]:
            if i == choisi and (page not in pages_scan or pts > attribution[pages_scan[page]][1]):
                pages_scan[page] = s
    conf["_pages_scan"] = pages_scan
    rapport["modele"] = conf.get("nom", f"modele_{choisi + 1}")
    rapport["pages_scan"] = {str(k): v for k, v in sorted(pages_scan.items())}
    rapport["pages_hors_modele"] = [s for s in range(1, nb + 1) if s not in pages_scan.values()]
    rapport["fiable"] = (all(rapport["pages"][s]["nette"] for s in pages_scan.values())
                         and not rapport["pages_hors_modele"])
    print(f"  -> modèle « {rapport['modele']} », pages du modèle -> scan : {rapport['pages_scan']}",
          file=sys.stderr)
    return conf, rapport


def appliquer_defauts(conf: dict, resultat: dict, verifications: dict):
    """Option "defaut": "<champ>" : une zone restée vide reprend la valeur d'un autre champ
    (ex. nom de naissance non rempli -> même nom que le nom d'usage)."""
    for nom, z in conf["zones"].items():
        source = z.get("defaut")
        if source and not resultat.get(nom) and resultat.get(source):
            resultat[nom] = resultat[source]
            verifications.setdefault(nom, {})["note"] = f"non rempli : repris de {source}"


def calibrer(pdf: str, conf: dict):
    """Dessine les zones sur chaque page concernée pour vérifier les coordonnées."""
    nb_pages = nombre_pages(pdf)
    presentes = (set(conf["_pages_scan"]) if "_pages_scan" in conf
                 else set(range(1, nb_pages + 1)))
    pages = sorted({z.get("page", 1) for z in conf["zones"].values() if z.get("page", 1) in presentes})
    for p in pages:
        img = page_preparee(pdf, p, conf).convert("RGB")
        d = ImageDraw.Draw(img)
        for nom, z in conf["zones"].items():
            if z.get("page", 1) != p:
                continue
            couleur = {"case": "blue", "signature": "green"}.get(z.get("type"), "red")
            for b in boites_de(z):
                d.rectangle(boite(img, conf, z, marge=0, b=b), outline=couleur, width=3)
                d.rectangle(boite(img, conf, z, b=b), outline="orange", width=1)
            if z.get("type") == "case":
                inter, trouve = interieur_case(ImageOps.grayscale(img), conf, z)
                d.rectangle(inter, outline="green" if trouve else "magenta", width=2)
            x0, y0, _, _ = boite(img, conf, z, marge=0)
            d.text((x0, max(0, y0 - 14)), nom, fill=couleur)
        sortie = f"calibrage_page{p}.png"
        img.save(sortie)
        print(f"-> {sortie} (rouge/bleu : zone, orange : zone + marge, vert : intérieur de case retrouvé, magenta : cadre non trouvé)", file=sys.stderr)


def extraire(pdf: str, conf: dict, pages_sortie: dict = None) -> dict:
    """Lit toutes les zones. Si `pages_sortie` est un dict, il reçoit les pages recalées
    {page du modèle: image}, dans le repère des zones (pour l'écran de validation)."""
    resultat, incertains, verifications = {}, [], {}
    taux, taux_pales = {}, {}
    recalage = {}
    pages = {}
    debut = time.time()
    ignores = []
    # les zones conditionnelles ("si") sont traitées après celles dont elles dépendent
    ordre = sorted(conf["zones"].items(), key=lambda kv: 1 if kv[1].get("si") else 0)
    nb_pages = nombre_pages(pdf)
    presentes = (set(conf["_pages_scan"]) if "_pages_scan" in conf
                 else set(range(1, nb_pages + 1)))
    pages_absentes = sorted({z.get("page", 1) for z in conf["zones"].values()
                             if z.get("page", 1) not in presentes})
    if pages_absentes:
        print(f"  page(s) {pages_absentes} du modèle absente(s) du document : ignorée(s)",
              file=sys.stderr)
    for nom, z in ordre:
        if z.get("page", 1) not in presentes:
            # page absente du scan (ex. notice RGPD non jointe) : zone non lue, sans alerte
            resultat[nom] = None
            continue
        condition = z.get("si")
        if condition and not resultat.get(condition):
            # champ dont dépend cette zone vide (ex. pas de nom de référent) : on ne lit pas
            resultat[nom] = False if z.get("type") == "case" else None
            ignores.append(nom)
            continue
        p = z.get("page", 1)
        if p not in pages:
            pages[p] = page_preparee(pdf, p, conf, recalage)
        img = pages[p]
        if z.get("type") == "signature":
            resultat[nom], encre = signature_presente(img, conf, z, p)
            print(f"  {nom:<25} encre ajoutée {encre:.4f}  {resultat[nom]}", file=sys.stderr)
            if 0 < encre < 2 * z.get("seuil", SEUIL_SIGNATURE) and not resultat[nom]:
                incertains.append(nom)          # quelques traces : à vérifier à l'œil
            continue
        if z.get("type") == "case":
            taux[nom] = taux_noir(img, conf, z)
            taux_pales[nom] = taux_encre_pale(img, conf, z)
            if not z.get("groupe") and taux[nom] <= z.get("seuil", SEUIL_CASE):
                taux[nom] = max(taux[nom], taux_pales[nom])     # coche à l'encre claire
            resultat[nom] = taux[nom] > z.get("seuil", SEUIL_CASE)
            print(f"  {nom:<25} noir {taux[nom]:.3f}  {resultat[nom]}", file=sys.stderr)
        else:
            t0 = time.time()
            encre = None if z.get("lire_imprime") else encre_ajoutee(img, conf, z, p)
            pale = None if z.get("lire_imprime") else encre_pale(img, conf, z, p)
            seuil_vide = z.get("seuil_vide", SEUIL_VIDE)
            niveau = None
            if pale and pale[0] >= seuil_vide and pale[1] > ENCRE_PALE:
                niveau = pale[1]
                print(f"  {nom:<25}   encre pâle ({pale[0]:.4f}, gris {niveau:.0f}) : zone renforcée",
                      file=sys.stderr)
            if encre is not None and encre < seuil_vide and not (pale and pale[0] >= seuil_vide):
                # rien d'écrit par rapport au formulaire vierge : inutile d'interroger le modèle
                resultat[nom] = None
                print(f"  {nom:<25}   vide (encre ajoutée {encre:.4f})", file=sys.stderr)
                continue
            valeur = lire_zone(img, conf, z, nom, niveau)
            if (valeur is None or "??" in valeur) and pale and pale[0] >= 3 * seuil_vide:
                # il y a de l'écriture mais le modèle n'a rien lu : 2e essai sur l'autre image
                # (renforcée, ou normale si la première était déjà renforcée)
                print(f"  {nom:<25}   écriture présente mais non lue : 2e essai", file=sys.stderr)
                autre = lire_zone(img, conf, z, nom, None if niveau is not None else pale[1])
                # toujours rien : à vérifier, plutôt que vide sans alerte
                valeur = autre if autre else (valeur or "??")
            if z.get("type") == "commune":
                verif = verifier_commune(valeur)
                verifications[nom] = verif
                # nom officiel si la correspondance est sûre, sinon lecture brute à valider
                valeur = verif["propose"] if verif["sur"] else valeur
                if not verif["sur"]:
                    incertains.append(nom)
            resultat[nom] = valeur
            if valeur and "??" in valeur and nom not in incertains:
                incertains.append(nom)
            print(f"  {nom:<25} {time.time() - t0:5.1f} s  {valeur!r}", file=sys.stderr)

    resoudre_groupes(taux, conf, resultat, incertains, taux_pales)

    # Vérification des ensembles rue + code postal + ville déclarés dans "adresses"
    for i, groupe in enumerate(conf.get("adresses", [])):
        cles = {role: groupe.get(role) for role in ("rue", "code_postal", "ville")}
        lus = {role: resultat.get(cle) if cle else None for role, cle in cles.items()}
        if not any(lus.values()):                 # adresse non remplie ou non lue
            continue
        verif = verifier_adresse(lus["rue"], lus["code_postal"], lus["ville"])
        verifications[groupe.get("nom", f"adresse_{i + 1}")] = verif
        if verif["sur"]:
            for role, cle in cles.items():
                if cle and verif["propose"].get(role):
                    resultat[cle] = verif["propose"][role]
                    if cle in incertains:
                        incertains.remove(cle)
        else:
            for cle in cles.values():
                if cle and cle not in incertains:
                    incertains.append(cle)
        etat = "OK" if verif["sur"] else "A VERIFIER"
        print(f"  adresse {i + 1}: {etat}  score {verif['score']}  {verif['ecarts']}", file=sys.stderr)

    if pages_absentes:
        resultat["pages_absentes"] = pages_absentes
    appliquer_formats(conf, resultat, incertains)
    normaliser_dates(conf, resultat, incertains, verifications)
    controler_annee_carte(conf, resultat, incertains, verifications)
    controler_prenoms(conf, resultat, incertains, verifications)
    appliquer_defauts(conf, resultat, verifications)
    controler_courriels(conf, resultat, incertains, verifications)

    # emplacement des zones (repère de l'image de référence = pages recalées)
    resultat["_zones"] = {nom: {"page": z.get("page", 1), "boites": boites_de(z)}
                          for nom, z in conf["zones"].items() if z.get("page", 1) in presentes}
    resultat["_repere"] = {"largeur": conf["ref_largeur"], "hauteur": conf["ref_hauteur"]}
    if pages_sortie is not None:
        pages_sortie.update(pages)

    if recalage:
        resultat["recalage"] = recalage
        if not all(i["fiable"] for i in recalage.values()):
            incertains.append("recalage")   # toute la fiche est à contrôler
    resultat["incertains"] = incertains
    if ignores:
        resultat["ignores"] = ignores
    if verifications:
        resultat["verifications"] = verifications
    print(f"Total : {time.time() - debut:.1f} s", file=sys.stderr)
    return resultat


def _telecharger(url: str, destination: Path) -> bool:
    print(f"  téléchargement de {url}", file=sys.stderr)
    try:
        req = urllib.request.Request(url, headers={"User-Agent": "ocr_zones (don du corps)"})
        with urllib.request.urlopen(req, timeout=120) as r:
            donnees = r.read()
        tmp = destination.with_suffix(destination.suffix + ".part")
        tmp.write_bytes(donnees)
        tmp.replace(destination)
        print(f"  -> {destination.name} ({len(donnees) / 1e6:.1f} Mo)", file=sys.stderr)
        return True
    except Exception as e:
        print(f"  ÉCHEC : {e}", file=sys.stderr)
        return False


def preparer(conf: dict = None, forcer: bool = False) -> bool:
    """Télécharge les fichiers de référence et vérifie que tout est en place."""
    global _COMMUNES, _PRENOMS
    ok = True
    print("Fichiers de référence", file=sys.stderr)
    # prénoms (Insee)
    zip_prenoms = PRENOMS_FICHIER.with_suffix(".zip")
    if forcer or not (PRENOMS_FICHIER.exists() or zip_prenoms.exists()):
        if not _telecharger(PRENOMS_URL, zip_prenoms):
            ok = False
            print("  -> téléchargez le « Fichier national » depuis la page Insee « Fichier des "
                  "prénoms » et enregistrez-le sous prenoms.zip dans " + str(DONNEES) + "", file=sys.stderr)
    _PRENOMS = None
    n = len(charger_prenoms())
    print(f"  prénoms : {n} prénoms chargés" if n else "  prénoms : AUCUN (fichier illisible ?)",
          file=sys.stderr)
    ok &= n > 0
    # communes (geo.api.gouv.fr)
    if forcer and COMMUNES_CACHE.exists():
        COMMUNES_CACHE.unlink()
    _COMMUNES = None
    n = len(charger_communes())
    print(f"  communes : {n} noms chargés" if n else "  communes : AUCUNE (réseau ?)", file=sys.stderr)
    ok &= n > 0

    print("Outils", file=sys.stderr)
    import shutil
    for outil in ("pdftoppm", "pdfinfo"):
        present = shutil.which(outil) is not None
        print(f"  {outil} : {'ok' if present else 'ABSENT (sudo apt install poppler-utils)'}",
              file=sys.stderr)
        ok &= present
    try:
        import cv2
        print(f"  OpenCV : ok ({cv2.__version__})", file=sys.stderr)
    except ImportError:
        print("  OpenCV : ABSENT (conda install -c conda-forge opencv)", file=sys.stderr)
        ok = False
    try:
        with urllib.request.urlopen(OLLAMA_URL.replace("/api/chat", "/api/tags"), timeout=5) as r:
            modeles = [m["name"] for m in json.load(r).get("models", [])]
        present = any(m == MODELE or m.split(":latest")[0] == MODELE for m in modeles)
        print(f"  Ollama : ok, modèle {MODELE} {'présent' if present else 'ABSENT (ollama pull ' + MODELE + ')'}",
              file=sys.stderr)
        ok &= present
    except Exception as e:
        print(f"  Ollama : injoignable ({e})", file=sys.stderr)
        ok = False
    for url, nom in ((GEOCODAGE_URL + "?q=Tours&type=municipality&limit=1", "géocodeur IGN"),):
        try:
            urllib.request.urlopen(url, timeout=10).read()
            print(f"  {nom} : ok", file=sys.stderr)
        except Exception as e:
            print(f"  {nom} : injoignable ({e})", file=sys.stderr)
            ok = False

    if conf:
        print("Formulaire", file=sys.stderr)
        for page, ref in sorted(conf.get("references", {}).items()):
            chemin = Path(conf.get("_dossier", ".")) / ref
            print(f"  page {page} : {ref} {'ok' if chemin.exists() else 'ABSENTE'}", file=sys.stderr)
            ok &= chemin.exists()
    print("Tout est prêt." if ok else "Des éléments manquent (voir ci-dessus).", file=sys.stderr)
    return ok


MODELES_DEFAUT = "modeles"   # répertoire des modèles utilisé si aucun n'est indiqué


def charger_modeles(chemins: list) -> list:
    """Charge les définitions de zones : fichiers .json et/ou répertoires (tous les .json
    contenant "zones" y sont pris). Sans argument : répertoire « modeles » du dossier
    courant, sinon celui à côté du script."""
    if not chemins:
        for d in (Path(MODELES_DEFAUT), Path(__file__).resolve().parent / MODELES_DEFAUT):
            if d.is_dir():
                chemins = [str(d)]
                break
        else:
            raise SystemExit(f"Aucun modèle : indiquez un fichier ou un répertoire de zones "
                             f"(ou créez le répertoire « {MODELES_DEFAUT} »).")
    fichiers = []
    for c in chemins:
        p = Path(c)
        fichiers += sorted(p.glob("*.json")) if p.is_dir() else [p]
    confs = []
    for f in fichiers:
        try:
            c = json.loads(f.read_text(encoding="utf-8"))
        except (json.JSONDecodeError, UnicodeDecodeError) as e:
            print(f"  {f.name} ignoré : JSON invalide ({e})", file=sys.stderr)
            continue
        if not isinstance(c, dict) or "zones" not in c:
            continue                    # autre fichier JSON du répertoire (résultat, cache…)
        c["_dossier"] = str(f.resolve().parent)   # références relatives au fichier de zones
        c.setdefault("nom", f.stem)
        confs.append(c)
        print(f"  modèle « {c['nom']} » ({f.name}, {len(c['zones'])} zones)", file=sys.stderr)
    if not confs:
        raise SystemExit("Aucun fichier de zones valide trouvé.")
    return confs


if __name__ == "__main__":
    args = [a for a in sys.argv[1:] if a != "--forcer"]
    if args and args[0] == "preparer":
        conf = {"references": {}, "_dossier": "/"}
        print("Modèles", file=sys.stderr)
        for c in charger_modeles(args[1:]):
            for page, ref in c.get("references", {}).items():
                conf["references"][f"{c['nom']} p.{page}"] = str((Path(c["_dossier"]) / ref).resolve())
        sys.exit(0 if preparer(conf, "--forcer" in sys.argv) else 1)
    if len(args) < 2 or args[0] not in ("calibrer", "extraire"):
        print(__doc__)
        sys.exit(1)
    action, pdf = args[0], args[1]
    if not Path(pdf).is_file():
        raise SystemExit(f"Fichier introuvable : {pdf}")
    print("Modèles", file=sys.stderr)
    confs = charger_modeles(args[2:])
    print("Identification du formulaire", file=sys.stderr)
    conf, rapport = identifier(pdf, confs)
    if action == "calibrer":
        calibrer(pdf, conf)
    else:
        resultat = extraire(pdf, conf)
        resultat["formulaire"] = rapport
        if not rapport["fiable"]:
            resultat["incertains"].append("formulaire")
        print(json.dumps(resultat, ensure_ascii=False, indent=2))
