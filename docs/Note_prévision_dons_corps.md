# Note méthodologique : prévision des dons du corps

Nov 30, 2026 · @Christophe

## Objet et résultats

Pour tenir durablement 250 décès reçus par an, le centre de Tours doit enregistrer environ 450 inscriptions par an (fourchette 420 à 460). Cette note explique comment ce chiffre est obtenu, à partir de l'export des inscrits (27 534 dossiers, données arrêtées au 30 novembre 2026).

- Un nouvel inscrit (âge médian 71 ans) finit au labo dans environ 50 % des cas : 22 % dans les 10 ans, 41 % dans les 20 ans.
- Les autres sortent par annulation ou par un décès non reçu.
- Grâce aux fortes inscriptions de 2023-2026, 300 inscriptions par an suffisent à rester autour de 235 décès jusqu'en 2040, mais pas au-delà.
- Environ 20 décès par an concernent des inscrits d'autres centres ; ils sont ajoutés à part.

## Données et nettoyage

Le modèle part d'un fichier avec une ligne par inscrit : année d'inscription, âge à l'inscription, sexe, année de décès, année d'annulation et devenir.

| Devenir | Dossiers | Traitement |
| --- | --- | --- |
| Présumé vivant | 11 307 | Encore inscrit, fait partie du stock projeté |
| Reçu au labo | 11 044 | Événement compté à son année de décès |
| Annulé | 3 507 | Sort du suivi à son année d'annulation |
| Présumé DCD | 908 | Tous ont plus de 110 ans ; suivis jusqu'à 110 ans |
| Décédé non reçu | 768 | Sort du suivi à son année de décès ; exclu si l'année manque (549) |

Sont aussi écartés :

- 352 dossiers sans année d'inscription, dont 306 d'autres centres. Leurs décès (20 par an en moyenne sur 2021-2025) sont ajoutés tels quels à la prévision.
- 191 dossiers sans année de naissance ou avec un âge impossible.
- 26 dossiers annulés ou décédés avant leur inscription.

Le sexe n'est renseigné pour les décès qu'à partir de 2017, et pour les annulations qu'à partir de 2023 environ. Quand il manque, il est tiré au hasard selon la proportion observée (57 % de femmes).

## Principe du modèle

Le modèle mesure, pour chaque profil d'inscrit, la probabilité annuelle d'être reçu au labo et celle de sortir autrement. Il s'agit de probabilités observées dans le fichier, pas de tables de mortalité nationales : elles incluent donc déjà les perdus de vue et les corps non reçus.

Un profil croise trois caractéristiques, recalculées chaque année :

- l'âge atteint, par tranche de 5 ans (de 15 à 105 ans et plus) ;
- l'ancienneté d'inscription : moins de 10 ans, 10 à 19 ans, 20 ans et plus ;
- le sexe.

Pour chaque année de la période de calage (2018-2025), on recense les inscrits actifs au 1er janvier, c'est-à-dire ni annulés, ni décédés, et âgés de 110 ans au plus. Chacun compte pour une année d'exposition dans son profil. Les probabilités se calculent ainsi :

```latex
h_{\text{labo}}(\text{profil}) = \frac{\text{nombre de corps reçus dans le profil}}{\text{années d'exposition du profil}}
```

```latex
h_{\text{sortie}}(\text{âge, ancienneté}) = \frac{\text{annulations} + \text{décès non reçus}}{\text{années d'exposition}}
```

La probabilité d'être reçu au labo est calculée séparément pour les hommes et pour les femmes, mais seulement quand le profil compte au moins 300 années d'exposition. Sinon, on prend le taux hommes et femmes confondus. La probabilité de sortie est calculée sans distinguer le sexe, faute de données.

L'écart entre les sexes est net. À 70-74 ans, dans les 10 premières années d'inscription, 1,1 % des femmes sont reçues au labo chaque année, contre 2,7 % des hommes. Sur toute la vie, 46 % des nouvelles inscrites finissent au labo, contre 56 % des nouveaux inscrits.

## Projection et inscriptions nécessaires

La projection fait vieillir les inscrits actuels année après année, puis ajoute chaque année un nombre N de nouveaux inscrits. On cherche ensuite la valeur de N qui donne 250 décès.

1. **Inscrits actuels.** On part de tous les inscrits actifs au 1er janvier 2026, y compris ceux inscrits en 2026. Chaque année, chacun est reçu au labo avec la probabilité de son profil, ou sort avec la probabilité de sortie. Le reste vieillit d'un an et gagne un an d'ancienneté. Les dossiers sortent du stock à 110 ans.
2. **Nouveaux inscrits.** À partir de 2027, on ajoute N inscrits par an. Ils ont le même profil d'âge et de sexe que les 2 539 inscrits de 2023-2026 : âge médian 71 ans, 56 % de femmes.
3. **Autres centres.** On ajoute 20 décès par an.
4. **Recherche de N.** Pour chaque horizon, on prend la plus petite valeur de N qui donne au moins 250 décès. Le rythme durable correspond à 230 décès propres divisés par 0,50 (la part des inscrits qui finissent au labo), soit environ 456.

| Inscriptions par an dès 2027 | Décès/an 2027 | 2030 | 2035 | 2040 | 2050 | 2060 |
| --- | --- | --- | --- | --- | --- | --- |
| 0 | 229 | 210 | 175 | 143 | 64 | 34 |
| 300 | 236 | 236 | 236 | 233 | 195 | 177 |
| 400 | 238 | 245 | 256 | 263 | 238 | 225 |
| 500 | 240 | 253 | 276 | 293 | 282 | 273 |
| 650 | 243 | 266 | 306 | 338 | 348 | 345 |
| 800 | 247 | 280 | 336 | 383 | 413 | 417 |

Pour atteindre 250 décès par an, il faut environ 465 inscriptions par an d'ici 2030, 375 d'ici 2035, 360 d'ici 2040, puis 430 à 460 pour s'y maintenir après 2045.

### Calendrier d'inscriptions pour rester à 250

Pour rester autour de 250 décès par an, il faut environ 390 inscriptions par an jusqu'en 2029, puis 340 à 350 vers 2035. Il faut ensuite remonter à 500 vers 2045-2048, puis se stabiliser autour de 450 à 465. Le creux vient des grosses cohortes de 2023-2026, dont les décès atteignent leur maximum entre 2035 et 2045. Quand elles s'épuisent, il faut plus d'inscriptions pour les remplacer.

Le calendrier vise 250 décès à partir de 2030 et lisse les variations d'une année sur l'autre. Les chiffres sont arrondis à 5 près. Avant 2030, on ne peut pas atteindre 250 sans un pic d'inscriptions irréaliste, car un inscrit ne décède en moyenne que plusieurs années plus tard.

| Année | Inscriptions à réaliser | Décès prévus | Dont inscrits déjà présents et autres centres |
| --- | --- | --- | --- |
| 2027 | 390 | 238 | 229 |
| 2028 | 390 | 241 | 224 |
| 2029 | 385 | 242 | 217 |
| 2030 | 380 | 244 | 210 |
| 2031 | 370 | 245 | 203 |
| 2032 | 355 | 248 | 198 |
| 2033 | 350 | 250 | 192 |
| 2034 | 340 | 251 | 185 |
| 2035 | 340 | 249 | 175 |
| 2036 | 345 | 249 | 167 |
| 2037 | 350 | 250 | 162 |
| 2038 | 360 | 250 | 156 |
| 2039 | 375 | 251 | 149 |
| 2040 | 395 | 253 | 143 |
| 2041 | 420 | 255 | 137 |
| 2042 | 445 | 256 | 130 |
| 2043 | 465 | 255 | 119 |
| 2044 | 485 | 252 | 107 |
| 2045 | 500 | 249 | 94 |
| 2046 | 510 | 246 | 81 |
| 2047 | 510 | 247 | 77 |
| 2048 | 505 | 248 | 72 |
| 2049 | 495 | 248 | 68 |
| 2050 | 490 | 249 | 64 |
| 2055 | 450 | 250 | 45 |
| 2060 | 445 | 251 | 34 |
| 2065 | 465 | 250 | 27 |
| 2070 | 465 | 250 | 24 |

Le modèle sous-estime les décès d'environ 7 % (voir Validation). Ces chiffres sont donc plutôt un plafond. Il vaut mieux refaire le calendrier chaque année avec le script.

### Variante : calendrier pour rester à 240

Pour tenir 240 décès reçus par an, autres centres compris, il faut environ 320 inscriptions par an jusqu'en 2036, puis remonter jusqu'à 490 vers 2046, et se stabiliser autour de 430 à 445. Le rythme durable est d'environ 436 inscriptions par an. Avec cet objectif, 240 est atteint dès 2028 à 2 décès près, sans pic d'inscriptions.

| Année | Inscriptions à réaliser | Décès prévus | Dont inscrits déjà présents et autres centres |
| --- | --- | --- | --- |
| 2027 | 320 | 236 | 229 |
| 2028 | 320 | 238 | 224 |
| 2029 | 320 | 238 | 217 |
| 2030 | 315 | 238 | 210 |
| 2031 | 315 | 238 | 203 |
| 2032 | 310 | 240 | 198 |
| 2033 | 315 | 241 | 192 |
| 2034 | 315 | 241 | 185 |
| 2035 | 320 | 239 | 175 |
| 2036 | 330 | 238 | 167 |
| 2037 | 340 | 239 | 162 |
| 2038 | 355 | 240 | 156 |
| 2039 | 370 | 241 | 149 |
| 2040 | 390 | 243 | 143 |
| 2041 | 415 | 245 | 137 |
| 2042 | 435 | 246 | 130 |
| 2043 | 455 | 244 | 119 |
| 2044 | 475 | 242 | 107 |
| 2045 | 485 | 238 | 94 |
| 2046 | 490 | 235 | 81 |
| 2047 | 485 | 236 | 77 |
| 2048 | 480 | 238 | 72 |
| 2049 | 470 | 238 | 68 |
| 2050 | 460 | 239 | 64 |
| 2055 | 430 | 240 | 45 |
| 2060 | 430 | 241 | 34 |
| 2065 | 445 | 240 | 27 |
| 2070 | 440 | 240 | 24 |

## Validation

Calé sur 2018-2021, le modèle prédit 746 corps reçus sur 2022-2025, alors qu'il y en a eu 806 : il les sous-estime de 7,4 %. Pour ce test, on part des inscrits actifs au 1er janvier 2022 et on ajoute les inscriptions réellement enregistrées de 2022 à 2025.

| Année | Prévu | Observé |
| --- | --- | --- |
| 2025 | 199 | 222 |
| 2024 | 191 | 199 |
| 2023 | 181 | 183 |
| 2022 | 174 | 202 |

Pour 2026, le modèle calé sur 2018-2025 prévoit 234 décès, autres centres compris. Au 30 novembre, on en compte 232. Comme il sous-estime légèrement, le besoin réel se situe plutôt dans le bas de la fourchette, vers 420 inscriptions par an.

## Limites et hypothèses

Le modèle suppose que l'avenir ressemble à 2018-2025. Les principales limites :

- **Les taux ne changent pas dans le temps.** La hausse de l'espérance de vie n'est pas intégrée. Une baisse de la mortalité d'environ 1 % par an demanderait sans doute 10 à 20 inscriptions de plus par an. La période de calage contient aussi les années covid (2020-2021).
- **Le profil des nouveaux inscrits ne change pas.** Des inscrits plus jeunes, ou une part d'hommes plus faible, augmenteraient le besoin.
- **Les annulations arrivent par vagues** (198 en 2013, 99 en 2020, 143 en 2025). Ce sont probablement des nettoyages administratifs. Selon qu'une vague tombe ou non dans la période de calage, le taux de sortie mesuré change.
- **La part de corps reçus ne change pas.** Les refus et les décès loin du centre sont supposés rester aussi fréquents.
- **Les données manquantes sont complétées ou écartées** : sexe tiré au hasard, décès non reçus sans année exclus. Il reste 1 257 présumés vivants de 100 à 110 ans, qui sont probablement déjà perdus de vue. Leur probabilité mesurée d'être reçus au labo est très faible, ce qui en tient compte.

## Reproduire le calcul

Le script prevision\_dons.py refait tout le calcul en une commande sur un nouvel export. Il faut Python 3 et la bibliothèque pandas.

```
python3 prevision_dons.py export.csv
```

- Les colonnes et les valeurs de « devenir » doivent rester identiques à celles de l'export actuel.
- L'année de référence est par défaut la dernière année complète. Les taux sont mesurés sur les 8 années précédentes, avec un contrôle automatique (calage sur la première moitié, prédiction de la seconde).
- Options : `--cible` (décès visés, 250 par défaut), `--annee-ref` (dernière année complète), `--annees-calage` (8 par défaut ; ne pas remonter avant 2018, car le sexe manque).
- Si l'écart du contrôle dépasse environ ±10 %, la prévision doit être lue avec prudence.

Le script produit aussi le calendrier annuel d'inscriptions, enregistré dans calendrier\_inscriptions.csv. L'option `--debut-cible` indique la première année où la cible doit être tenue, et `--lissage` (0,2 par défaut) limite les à-coups. Les deux calendriers de cette note s'obtiennent avec :

```
python3 prevision_dons.py export.csv --cible 250 --debut-cible 2030
python3 prevision_dons.py export.csv --cible 240 --debut-cible 2028
```
