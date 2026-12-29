# Serveur OCR de l'extension CiviCRM don_corps

Ce dossier contient la partie à installer sur un serveur **Ubuntu avec une carte NVIDIA**. Elle lit les
formulaires d'inscription au don du corps scannés. CiviCRM (extension don_corps) envoie les PDF,
récupère les lectures et demande le PDF final tamponné. **C'est toujours CiviCRM qui ouvre la connexion** :
le serveur OCR ne se connecte jamais à CiviCRM.

```
Machine CiviCRM                                    Serveur OCR Ubuntu
CiviCRM ──► 127.0.0.1:8765 (agent du tunnel) ══ tunnel SSH, port 22 ou autre ══► sshd (compte tunnel-ocr)
                                                                                  │
                                                     service OCR 127.0.0.1:8765 ◄─┘ (compte ocr, jeton)
                                                                                  │
                                                     Ollama 127.0.0.1:11434 (GPU) ◄┘
```

Seul le port SSH est ouvert au réseau. Le service OCR et Ollama n'écoutent que sur le serveur lui-même.

La version de ce dossier (fichier `VERSION`) doit être celle que l'extension attend. La page
**Réglages de la lecture OCR** de CiviCRM signale une différence entre les deux.

## Contenu

| Fichier | Rôle |
| --- | --- |
| `installer.sh` | installe ou met à jour le service (`sudo bash installer.sh`) |
| `ocr.service` | service systemd cloisonné |
| `serveur_ocr.py`, `ocr_zones.py` | service HTTP et lecture des zones |
| `requirements.txt` | bibliothèques Python |
| `modeles/` | zones et images de référence des formulaires (Tours 3 pages, national BO 2023 2 pages) |
| `tunnel/tunnel-ocr.conf` | restrictions SSH du compte du tunnel (Ubuntu) |
| `tunnel/ocr-tunnel.sh` | garde le tunnel ouvert, et le ferme quand l'OCR est désactivé dans CiviCRM |
| `tunnel/ocr-tunnel.service` | tunnel permanent sur un serveur CiviCRM Linux |
| `tunnel/fr.don-corps.ocr-tunnel.plist` | tunnel permanent sur un Mac (poste de développement) |
| `construire.sh` | fabrique l'archive à distribuer (dans le dépôt seulement) |

## 1. Prérequis

- Ubuntu 22.04 ou 24.04, carte NVIDIA d'au moins 12 Go, pilote installé (`nvidia-smi` affiche la carte) ;
- accès sortant à ollama.com, pypi.org et files.pythonhosted.org pour l'installation, puis à
  data.geopf.fr, geo.api.gouv.fr et www.insee.fr pour les vérifications (adresses, communes, prénoms) ;
- côté CiviCRM : l'extension don_corps, un client OpenSSH, l'accès au port SSH du serveur OCR.

```bash
sudo apt update
sudo apt install -y poppler-utils python3-venv openssh-server ufw curl openssl
```

## 2. Ollama

```bash
curl -fsSL https://ollama.com/install.sh | sh
sudo systemctl edit ollama
```
Écrivez ces lignes. L'en-tête `[Service]` est obligatoire, sinon le réglage est ignoré :
```ini
[Service]
Environment="OLLAMA_CONTEXT_LENGTH=16384"
```
```bash
sudo systemctl daemon-reload && sudo systemctl restart ollama
ollama pull qwen3-vl:8b-instruct          # la variante instruct, pas la variante « réflexion »
ss -ltnp | grep 11434                      # doit montrer 127.0.0.1:11434
ollama run qwen3-vl:8b-instruct "Réponds juste OK"     # puis /bye
ollama ps                                  # CONTEXT 16384, 100% GPU
```

## 3. Service OCR

```bash
tar xzf ocr-don-corps-<version>.tar.gz
cd ocr-don-corps-<version>
sudo bash installer.sh
```

Le script installe les paquets manquants et crée le compte `ocr`. Il copie le code et les modèles dans
`/opt/ocr-don-corps`, crée l'environnement Python et génère le jeton dans `/etc/ocr-don-corps/ocr.env`.
Il télécharge les fichiers de référence dans `/var/lib/ocr-don-corps/donnees`, puis démarre le service
sur `127.0.0.1:8765`.

```bash
sudo cat /etc/ocr-don-corps/ocr.env        # jeton à recopier dans les Réglages OCR de CiviCRM
JETON=$(sudo grep -oP '(?<=OCR_JETON=).*' /etc/ocr-don-corps/ocr.env)
curl -s -H "Authorization: Bearer $JETON" http://127.0.0.1:8765/sante
journalctl -u ocr -n 30
```

**Mise à jour** : décompressez la nouvelle archive et relancez `sudo bash installer.sh`. Le jeton,
l'environnement Python et les données sont conservés.

**Vos propres modèles** : si vous avez calibré vos zones dans un autre dossier, lancez
`sudo MODELES=/chemin/vers/modeles bash installer.sh`.

**Données de référence** : si le téléchargement des prénoms échoue, récupérez le fichier national des
prénoms sur insee.fr. Enregistrez-le sous `/var/lib/ocr-don-corps/donnees/prenoms.zip`, puis lancez
`sudo chown ocr:ocr` et `sudo chmod 600` sur ce fichier. La liste des communes se renouvelle seule tous les
90 jours.

## 4. Tunnel SSH

**Sur Ubuntu**, créez le compte du tunnel et ses restrictions :
```bash
sudo adduser --system --group --home /home/tunnel-ocr --shell /usr/sbin/nologin tunnel-ocr
getent passwd tunnel-ocr        # doit finir par :/home/tunnel-ocr:/usr/sbin/nologin
                                # si /nonexistent : sudo usermod -d /home/tunnel-ocr tunnel-ocr
sudo install -d -m 700 -o tunnel-ocr -g tunnel-ocr /home/tunnel-ocr/.ssh
sudo install -m 644 tunnel/tunnel-ocr.conf /etc/ssh/sshd_config.d/
sudo sshd -t && sudo systemctl reload ssh
```

**Côté CiviCRM**, créez une clé réservée au tunnel :
```bash
# serveur Linux
sudo mkdir -p /etc/ocr-tunnel
sudo ssh-keygen -t ed25519 -N '' -C civicrm-ocr -f /etc/ocr-tunnel/id_ed25519
# Mac
ssh-keygen -t ed25519 -N '' -C civicrm-ocr -f ~/.ssh/ocr_tunnel
```

**Sur Ubuntu**, enregistrez la clé publique sur une seule ligne, précédée de ses restrictions :
```bash
echo 'restrict,port-forwarding,permitopen="127.0.0.1:8765" ssh-ed25519 AAAA… civicrm-ocr' \
  | sudo tee /home/tunnel-ocr/.ssh/authorized_keys
sudo chown tunnel-ocr:tunnel-ocr /home/tunnel-ocr/.ssh/authorized_keys
sudo chmod 600 /home/tunnel-ocr/.ssh/authorized_keys
```

**Côté CiviCRM**, enregistrez l'empreinte du serveur OCR, puis comparez-la avec celle d'Ubuntu
(`ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub`). Les valeurs `SHA256:` doivent être identiques :
```bash
ssh-keyscan -p <port SSH> <adresse du serveur OCR> > known_hosts_ocr && ssh-keygen -lf known_hosts_ocr
```
Placez ce fichier dans `/etc/ocr-tunnel/known_hosts` sur un serveur Linux, ou dans `~/.ssh/known_hosts_ocr`
sur un Mac.

**Tunnel permanent.** Ne modifiez pas les fichiers de `tunnel/` : ce sont des modèles, livrés avec l'extension.
1. Dans CiviCRM, ouvrez *Réglages de la lecture OCR*. Cochez « Utiliser l'OCR », remplissez le serveur OCR, son port SSH,
   l'adresse `http://127.0.0.1:8765` et le jeton, puis enregistrez.
2. Rouvrez la page et dépliez « Installer ou mettre à jour le tunnel SSH ». Lancez les commandes affichées dans un
   terminal de la machine CiviCRM. Elles installent `ocr-tunnel.sh` et le service, déjà rempli avec vos valeurs.
3. Rechargez la page : elle indique si la connexion fonctionne et si les versions concordent.

Relancez ces commandes après un changement de serveur ou de port. Quand la case « Utiliser l'OCR » est décochée,
CiviCRM l'écrit dans un fichier d'état et `ocr-tunnel.sh` ferme le tunnel en quelques secondes ; il le rouvre quand elle
est recochée.

## 5. Pare-feu et durcissement

Gardez une session SSH ouverte pendant ces commandes. L'adresse à autoriser est celle que voit Ubuntu :
lancez `ss -tn state established '( sport = :<port SSH> )'` pendant que le tunnel est ouvert.
```bash
sudo ufw allow from <adresse ou plage de CiviCRM> to any port <port SSH> proto tcp
sudo ufw default deny incoming
sudo ufw enable
```
Le port 8765 n'est jamais ouvert. Dans `/etc/ssh/sshd_config`, mettez `PasswordAuthentication no` et
`PermitRootLogin no`. Vous pouvez aussi installer `fail2ban`. Limitez la conservation des journaux avec
`MaxRetentionSec=7day` dans `/etc/systemd/journald.conf`. Les formulaires contiennent des données de santé :
déclarez le traitement à votre délégué à la protection des données.

## 6. Dépannage

| Symptôme | Solution |
| --- | --- |
| `Permission denied (publickey)` ; journal SSH : `Connection closed by authenticating user tunnel-ocr … [preauth]` | dossier personnel `/nonexistent` → `sudo usermod -d /home/tunnel-ocr tunnel-ocr` ; sinon comparer les empreintes de la clé |
| `account is locked` | `sudo usermod -p '*' tunnel-ocr` |
| `bad ownership or modes` | `/home/tunnel-ocr` 755 root, `.ssh` 700, `authorized_keys` 600 tunnel-ocr |
| Tunnel toujours ouvert, OCR désactivé | ancien service sans `ocr-tunnel.sh` : relancer les commandes affichées sur la page des réglages |
| CiviCRM : `cURL error 28` | tunnel fermé ou VPN coupé ; vérifier `systemctl status ocr-tunnel` ou l'agent du Mac |
| Réponse 401 | jeton différent entre `ocr.env` et les Réglages OCR |
| Lecture très lente, `ollama ps` montre CONTEXT 4096 | en-tête `[Service]` manquant dans `systemctl edit ollama` |
| Champs écrits en bleu ou peu contrastés non lus | version 1.0.1 ou plus : le prétraitement renforce ces zones. Pour comparer sans prétraitement : `OCR_PRETRAITEMENT=0` dans `ocr.env`, puis `sudo systemctl restart ocr` |
| Plus d'une minute par zone | utiliser `qwen3-vl:8b-instruct` |
| Versions différentes signalées dans CiviCRM | installer l'archive de la même version que l'extension |

Journaux : `journalctl -u ocr`, `journalctl -u ssh`. Sur le Mac : `~/Library/Logs/ocr-tunnel.log`.

## Pour les développeurs : fabriquer l'archive

```bash
cd don_corps/serveur-ocr
echo 1.1.0 > VERSION          # même numéro que <version> dans info.xml
bash construire.sh            # -> dist/ocr-don-corps-1.1.0.tar.gz et son .sha256
```
Joignez l'archive et son empreinte à chaque version publiée de l'extension. Le dossier `dist/` n'est pas versionné.
