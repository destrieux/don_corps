#!/usr/bin/env python3
"""
Prévision des décès annuels reçus au labo et du nombre d'inscriptions nécessaires.

Usage :
    python3 prevision_dons.py export.csv
    python3 prevision_dons.py export.csv --cible 250 --annee-ref 2026 --annees-calage 8

Fichier attendu (séparateur ;), colonnes :
    id;centre_inscription;annee_inscription;annee_naissance;age_a_inscription;
    genre;annee_deces;ann_annulation;devenir
Valeurs de « devenir » : Recu au labo, Presume vivant, Annule, Presume DCD, Decede non recu

Méthode :
  1. Pour chaque année de la période de calage, on prend les inscrits encore « actifs »
     (ni annulés, ni décédés avant cette année, âge <= 110).
  2. On mesure, par tranche d'âge atteint (5 ans), ancienneté d'inscription (0-9, 10-19, 20+)
     et sexe, la probabilité annuelle d'être reçu au labo ; et par âge × ancienneté
     la probabilité de sortir autrement (annulation, décès non reçu).
  3. On fait vieillir les inscrits actuels avec ces probabilités, puis on ajoute chaque
     année N nouveaux inscrits ayant le profil (âge, sexe) des inscrits des 4 dernières années.
  4. On ajoute la moyenne annuelle des décès d'inscrits d'autres centres (sans année d'inscription).
  5. Contrôle : calage sur la première moitié de la période, prédiction de la seconde.
  6. Calendrier : inscriptions année par année (≥ 0) qui gardent les décès au plus près de la
     cible à partir de --debut-cible, en lissant les variations (moindres carrés).
     Exemple : python3 prevision_dons.py export.csv --cible 240 --debut-cible 2028
"""
import argparse
import sys

import numpy as np
import pandas as pd

AGE_MAX = 110


def tranche_age(a):
    return np.minimum(a // 5 * 5, 105).astype(int)


def tranche_anc(t):
    return np.select([t < 10, t < 20], [0, 10], 20)


def charger(chemin, rapport):
    d = pd.read_csv(chemin, sep=";", dtype=str)
    d.columns = [c.strip() for c in d.columns]
    for c in ["annee_inscription", "annee_naissance", "age_a_inscription", "annee_deces", "ann_annulation"]:
        d[c] = pd.to_numeric(d[c], errors="coerce")
    d["devenir"] = d["devenir"].str.strip()
    rapport.append(f"Lignes lues : {len(d)}")
    rapport.append("Devenir : " + ", ".join(f"{k} {v}" for k, v in d.devenir.value_counts().items()))

    autres = d[d.annee_inscription.isna() & (d.devenir == "Recu au labo")]
    sans_ai = d.annee_inscription.isna()
    sans_age = d.annee_inscription.notna() & ~d.age_a_inscription.between(15, AGE_MAX)
    rapport.append(f"Sans année d'inscription : {sans_ai.sum()} "
                   f"(dont {(sans_ai & (d.centre_inscription != 'Tours')).sum()} autres centres) — comptés à part")
    rapport.append(f"Âge absent ou hors 15-{AGE_MAX} ans : {sans_age.sum()} — exclus")
    dnr = (d.devenir == "Decede non recu") & d.annee_deces.isna()
    rapport.append(f"Décédés non reçus sans année : {dnr.sum()} — exclus")
    incoh = (d.ann_annulation < d.annee_inscription) | (d.annee_deces < d.annee_inscription)
    rapport.append(f"Annulation ou décès avant inscription : {incoh.sum()} — exclus")

    d = d[~sans_ai & ~sans_age & ~dnr & ~incoh].copy()
    rng = np.random.default_rng(0)
    connu = d.genre.isin(["Female", "Male"])
    part_f = (d.genre[connu] == "Female").mean()
    d["sx"] = d.genre.where(connu, np.where(rng.random(len(d)) < part_f, "Female", "Male"))
    d["ai"] = d.annee_inscription.astype(int)
    d["age"] = d.age_a_inscription
    d["sortie"] = np.select([d.devenir == "Annule", d.annee_deces.notna()],
                            [d.ann_annulation, d.annee_deces], np.nan)
    d["type"] = np.select([d.devenir == "Recu au labo", d.devenir.isin(["Annule", "Decede non recu"])],
                          ["r", "x"], "")
    return d, autres


def caler(d, y0, y1):
    lignes = []
    for y in range(y0, y1 + 1):
        at = d[(d.ai <= y) & (d.sortie.isna() | (d.sortie >= y)) & (d.age + y - d.ai <= AGE_MAX)]
        ev = at.sortie == y
        lignes.append(pd.DataFrame({
            "s": at.sx.values, "t": tranche_anc(y - at.ai.values), "a": tranche_age(at.age.values + y - at.ai.values),
            "e": 1.0, "r": (ev & (at.type == "r")).astype(float).values,
            "x": (ev & (at.type == "x")).astype(float).values}))
    X = pd.concat(lignes)
    P = X.groupby(["t", "a"])[["e", "r", "x"]].sum()
    P["hr_p"], P["hx"] = P.r / P.e, P.x / P.e
    R = X.groupby(["s", "t", "a"])[["e", "r"]].sum()
    R["hr"] = np.where(R.e >= 300, R.r / R.e, np.nan)
    H = R.reset_index().merge(P[["hr_p", "hx"]].reset_index(), on=["t", "a"], how="outer")
    H["hr"] = H.hr.fillna(H.hr_p)
    return H[["s", "t", "a", "hr", "hx"]].fillna(0)


def projeter(H, S, y0, y1):
    """S : DataFrame ag (âge en y0), du (ancienneté en y0), sx, w (poids)."""
    out = {}
    S = S.copy()
    for y in range(y0, y1 + 1):
        S = S[S.ag <= AGE_MAX]
        k = pd.DataFrame({"s": S.sx.values, "t": tranche_anc(S.du.values), "a": tranche_age(S.ag.values)})
        h = k.merge(H, on=["s", "t", "a"], how="left").fillna(0)
        out[y] = float((S.w.values * h.hr.values).sum())
        S = S.assign(w=S.w.values * (1 - h.hr.values - h.hx.values), ag=S.ag + 1, du=S.du + 1)
    return out


def stock(d, annee, max_ai):
    st = d[(d.ai <= max_ai) & (d.sortie.isna() | (d.sortie >= annee))]
    return pd.DataFrame({"ag": st.age + annee - st.ai, "du": annee - st.ai, "sx": st.sx, "w": 1.0})


def main():
    p = argparse.ArgumentParser()
    p.add_argument("fichier")
    p.add_argument("--cible", type=float, default=250, help="décès annuels visés (défaut 250)")
    p.add_argument("--annee-ref", type=int, default=None,
                   help="dernière année COMPLÈTE de données (défaut : année du dernier décès - 1)")
    p.add_argument("--annees-calage", type=int, default=8, help="nombre d'années pour mesurer les taux (défaut 8)")
    p.add_argument("--sortie", default="prevision_resultats.csv")
    p.add_argument("--calendrier", default="calendrier_inscriptions.csv", help="fichier du calendrier annuel")
    p.add_argument("--debut-cible", type=int, default=None,
                   help="première année où la cible doit être tenue (défaut : année en cours + 2)")
    p.add_argument("--lissage", type=float, default=0.2,
                   help="limite les à-coups du calendrier (plus grand = plus régulier, moins précis ; défaut 0.2)")
    a = p.parse_args()

    rapport = []
    d, autres = charger(a.fichier, rapport)
    ref = a.annee_ref or int(d.annee_deces.max()) - 1
    y0 = ref - a.annees_calage + 1
    debut = ref + 1  # première année projetée (année en cours)
    autres_an = autres[autres.annee_deces.between(ref - 4, ref)].shape[0] / 5

    print("=== Contrôle des données ===")
    print("\n".join(rapport))
    print(f"\nAnnée de référence (dernière complète) : {ref} ; taux mesurés sur {y0}-{ref}")
    print(f"Décès d'inscrits d'autres centres : {autres_an:.1f}/an (moyenne {ref-4}-{ref})")

    # Contrôle : calage sur la 1re moitié, prédiction de la 2de
    mid = y0 + a.annees_calage // 2
    Hb = caler(d, y0, mid - 1)
    pred = projeter(Hb, stock(d, mid, mid - 1), mid, ref)
    for c in range(mid, ref + 1):
        nc = d[d.ai == c]
        o = projeter(Hb, pd.DataFrame({"ag": nc.age, "du": 0, "sx": nc.sx, "w": 1.0}), c, ref)
        for y in o:
            pred[y] += o[y]
    obs = d[(d.type == "r") & d.annee_deces.between(mid, ref)].groupby("annee_deces").size()
    print(f"\n=== Contrôle : calage {y0}-{mid-1}, prédiction {mid}-{ref} ===")
    for y in range(mid, ref + 1):
        print(f"  {y} : prévu {pred[y]:.0f}  observé {obs.get(y, 0)}")
    ecart = sum(pred.values()) / max(obs.sum(), 1) - 1
    print(f"  Écart total : {ecart:+.1%}")

    # Projection
    H = caler(d, y0, ref)
    base = projeter(H, stock(d, debut, debut), debut, debut + 75)
    nouv = d[d.ai.between(debut - 3, debut)]
    print(f"\nProfil des nouveaux inscrits ({debut-3}-{debut}) : {len(nouv)} inscrits, "
          f"âge médian {nouv.age.median():.0f} ans, {(nouv.sx=='Female').mean():.0%} de femmes")
    un = projeter(H, pd.DataFrame({"ag": nouv.age.values, "du": 0, "sx": nouv.sx.values,
                                   "w": 1.0 / len(nouv)}), 0, 60)
    o = np.array([un[k] for k in sorted(un)])
    print(f"Part des nouveaux inscrits reçus au labo : {o[:10].sum():.0%} à 10 ans, "
          f"{o[:20].sum():.0%} à 20 ans, {o.sum():.0%} sur la vie")

    def total(Y, N):
        return base[Y] + N * o[:Y - debut].sum() + autres_an

    print(f"\n=== Décès prévus en {debut} (année en cours) : {base[debut] + autres_an:.0f} ; "
          f"observés à ce jour : {(d.annee_deces == debut).sum() + autres[autres.annee_deces == debut].shape[0]} ===")
    print(f"\nInscriptions/an nécessaires pour {a.cible:.0f} décès/an (à partir de {debut+1}) :")
    print(f"  rythme durable (long terme) : {(a.cible - autres_an) / o.sum():.0f}")
    for Y in [debut + 4, debut + 9, debut + 14, debut + 19, debut + 24]:
        n = next((n for n in range(0, 5000, 5) if total(Y, n) >= a.cible), None)
        print(f"  pour l'atteindre en {Y} : {n}")

    annees = [debut + 1, debut + 4, debut + 9, debut + 14, debut + 24, debut + 34]
    lignes = []
    print("\nDécès/an prévus selon le nombre d'inscriptions/an :")
    print("  inscr./an " + " ".join(f"{y:>6}" for y in annees))
    for N in [0, 300, 400, 500, 650, 800]:
        v = [total(y, N) for y in annees]
        print(f"  {N:>9} " + " ".join(f"{x:>6.0f}" for x in v))
        lignes.append({"inscriptions_par_an": N, **{str(y): round(x) for y, x in zip(annees, v)}})
    pd.DataFrame(lignes).to_csv(a.sortie, sep=";", index=False)
    print(f"\nTableau enregistré dans {a.sortie}")

    # Calendrier : inscriptions année par année pour rester à la cible
    cal = calendrier(base, o, autres_an, a.cible, debut, a.debut_cible or debut + 2, a.lissage)
    print(f"\n=== Calendrier pour rester à {a.cible:.0f} décès/an (cible visée dès {a.debut_cible or debut + 2}) ===")
    print("  année  inscriptions  décès prévus  dont inscrits actuels + autres centres")
    for r in cal.itertuples():
        if r.annee <= debut + 24 or (r.annee <= debut + 44 and r.annee % 5 == 0):
            print(f"  {r.annee}  {r.inscriptions:>12}  {r.deces_prevus:>12}  {r.deces_sans_nouveaux:>10}")
    cal.to_csv(a.calendrier, sep=";", index=False)
    print(f"\nCalendrier complet enregistré dans {a.calendrier}")


def calendrier(base, o, autres_an, cible, debut, debut_cible, lissage, fin=None):
    """Inscriptions annuelles (≥ 0) qui gardent les décès au plus près de la cible à partir de
    debut_cible, en limitant les à-coups d'une année sur l'autre (moindres carrés lissés)."""
    fin = fin or debut + 74
    Y = list(range(debut + 1, fin + 1))
    n = len(Y)
    A = np.array([[o[y - c] if 0 <= y - c < len(o) else 0.0 for c in Y] for y in Y])
    bs = np.array([base.get(y, 0.0) for y in Y])
    w = np.array([1.0 if y >= debut_cible else 0.0 for y in Y])
    M = np.vstack([A * w[:, None], lissage * np.diff(np.eye(n), axis=0)])
    v = np.concatenate([(cible - bs - autres_an) * w, np.zeros(n - 1)])
    try:
        from scipy.optimize import lsq_linear
        N = lsq_linear(M, v, bounds=(0, np.inf)).x
    except ImportError:  # sans scipy : moindres carrés simples, valeurs négatives ramenées à 0
        N = np.clip(np.linalg.lstsq(M, v, rcond=None)[0], 0, None)
    dec = A @ N + bs + autres_an
    return pd.DataFrame({"annee": Y, "inscriptions": (5 * np.round(N / 5)).astype(int),
                         "deces_prevus": np.round(dec).astype(int),
                         "deces_sans_nouveaux": np.round(bs + autres_an).astype(int)})


if __name__ == "__main__":
    main()
