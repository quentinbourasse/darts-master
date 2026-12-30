# Déployer Darts Master sur un VPS OVHcloud

Cette procédure utilise un VPS **Ubuntu 24.04 LTS**, **Nginx** pour servir le site et **Let’s Encrypt** pour activer HTTPS. Le contenu à publier se trouve dans `src/web/static`. Les parties, l’historique et l’analyse vidéo restent dans le navigateur. Le VPS sert les fichiers du site, sans build ni base de données. [Premiers pas avec un VPS OVHcloud](https://docs.ovhcloud.com/fr/guides/bare-metal-cloud/virtual-private-servers/starting-with-a-vps)

Les exemples utilisent `darts.example.com` et `203.0.113.10`. Remplacez-les par votre sous-domaine et l’IPv4 publique affichée dans la console OVHcloud. Le nom d’utilisateur SSH `ubuntu` est à adapter si votre e-mail de livraison indique un autre compte. Vous pouvez utiliser un nouveau sous-domaine pour tester le VPS pendant que votre site GitHub Pages reste accessible.

## 1. Préparer le VPS et le DNS

1. Dans la console OVHcloud, ouvrez **Bare Metal Cloud → VPS** et récupérez l’IPv4 publique. Pour un nouveau VPS, choisissez Ubuntu 24.04 LTS et ajoutez votre clé SSH si l’option est disponible. Consultez l’e-mail de livraison pour la première connexion. [Gestion d’un VPS dans la console OVHcloud](https://docs.ovhcloud.com/fr/guides/bare-metal-cloud/virtual-private-servers/understand-vps-control-panel)
2. Dans la zone DNS du domaine, ajoutez un enregistrement **A** pour le sous-domaine `darts`, avec l’IPv4 du VPS comme cible. Si ce nom possède déjà un enregistrement **AAAA**, vérifiez qu’il pointe vers une IPv6 effectivement configurée sur le VPS. [Gestion des enregistrements DNS OVHcloud](https://docs.ovhcloud.com/fr/guides/web-cloud/domains/faq-domain-dns)
3. Vérifiez que le port SSH du VPS et les ports TCP **80** et **443** sont autorisés si vous utilisez un pare-feu local ou le pare-feu réseau OVHcloud. Gardez votre session SSH ouverte lorsque vous modifiez les règles. [Pare-feu réseau OVHcloud](https://docs.us.ovhcloud.com/en/bare-metal-cloud/dedicated-servers/firewall-network)

Depuis PowerShell, connectez-vous et installez Nginx sur le VPS.

```powershell
ssh ubuntu@203.0.113.10
```

Dans la session SSH, exécutez les commandes suivantes.

```bash
sudo apt update
sudo apt upgrade
sudo apt install nginx snapd
sudo systemctl enable --now nginx
```

## 2. Envoyer les fichiers depuis Windows

Dans **PowerShell sur votre PC**, placez-vous à la racine du projet. L’archive contient `index.html` à sa racine ainsi que les dossiers `camera-model` et `announcer-en`.

```powershell
Set-Location 'C:\Data\Developpement\darts-master'
$Vps = 'ubuntu@203.0.113.10'
$Archive = Join-Path $env:TEMP 'darts-master-static.tar.gz'
tar.exe -czf $Archive -C '.\src\web\static' .
if ($LASTEXITCODE -ne 0) { throw "Échec de la création du fichier d’archive." }
scp.exe $Archive "${Vps}:darts-master-static.tar.gz"
```

Dans la **session SSH**, extrayez chaque publication dans son propre dossier. Le lien `current` désigne la version affichée par Nginx et permet de revenir à une publication précédente.

```bash
sudo install -d -m 0755 /var/www/darts-master/releases
release=$(sudo mktemp -d /var/www/darts-master/releases/release-XXXXXXXX)
sudo tar -xzf "$HOME/darts-master-static.tar.gz" -C "$release" --no-same-owner --no-same-permissions &&
  sudo chmod -R a+rX "$release" &&
  test -s "$release/index.html" &&
  test -s "$release/camera-model/deepdarts-d1.tflite" &&
  test -s "$release/camera-model/deepdarts-d2.tflite" &&
  test -s "$release/announcer-en/index.json" &&
  sudo ln -sfnT "$release" /var/www/darts-master/current
```

Si une commande échoue, corrigez l’erreur avant de poursuivre. Vous pouvez vérifier la version sélectionnée avec `readlink /var/www/darts-master/current`.

## 3. Configurer Nginx

Sur le VPS, ouvrez le fichier avec `sudo nano /etc/nginx/sites-available/darts-master`. Collez la configuration ci-dessous en remplaçant `darts.example.com`. L’emplacement dédié aux fichiers `.wasm` permet au navigateur de charger le moteur DeepDarts avec le type de contenu attendu. [Guide des fichiers statiques Nginx](https://nginx.org/en/docs/beginners_guide.html)

```nginx
server {
    listen 80;
    server_name darts.example.com;
    root /var/www/darts-master/current;
    index index.html;

    add_header Content-Security-Policy "frame-ancestors 'none'" always;
    add_header X-Frame-Options DENY always;
    add_header X-Content-Type-Options nosniff always;
    add_header Referrer-Policy no-referrer always;
    add_header Permissions-Policy "camera=(self), microphone=(), geolocation=()" always;

    location ~ /\. {
        deny all;
    }
    location / {
        try_files $uri $uri/ =404;
    }

    location ~ \.wasm$ {
        types { application/wasm wasm; }
        try_files $uri =404;
    }
}
```

Activez le site et rechargez Nginx si la configuration passe le contrôle.

```bash
sudo ln -sfnT /etc/nginx/sites-available/darts-master /etc/nginx/sites-enabled/darts-master
sudo nginx -t && sudo systemctl reload nginx
```

Depuis votre **PC**, vérifiez le DNS et l’accès HTTP avant de demander le certificat. L’enregistrement **A** doit renvoyer l’IPv4 du VPS et la page d’accueil doit répondre `200`.

```powershell
Resolve-DnsName darts.example.com -Type A
curl.exe -I http://darts.example.com/
```

## 4. Activer HTTPS

La caméra du navigateur utilise un contexte sécurisé. Sur le VPS, installez Certbot, demandez un certificat et activez la redirection HTTP vers HTTPS. Le domaine doit déjà pointer vers le serveur et le port 80 doit rester accessible pour la validation HTTP. [Instructions Certbot pour Nginx](https://certbot.eff.org/instructions?os=snap&ws=nginx) · [Accès à la caméra et contextes sécurisés](https://developer.mozilla.org/fr/docs/Web/API/MediaDevices/getUserMedia)

```bash
sudo snap install --classic certbot
sudo /snap/bin/certbot --nginx --redirect -d darts.example.com
sudo /snap/bin/certbot renew --dry-run
```

Ouvrez `https://darts.example.com/` sur le PC et le téléphone. Lancez une partie, rechargez la page pour vérifier sa reprise, puis essayez **Caméra** et autorisez son accès. Le premier chargement récupère le modèle DeepDarts et son moteur WebAssembly. Si la détection classique seule s’affiche, contrôlez les fichiers publiés et la réponse du serveur.

```powershell
curl.exe -I https://darts.example.com/camera-model/litert_wasm_internal.wasm
curl.exe -I https://darts.example.com/camera-model/deepdarts-d2.tflite
curl.exe -I https://darts.example.com/
```

Les deux fichiers doivent répondre `200`. Le premier doit avoir le type `application/wasm`. La page doit présenter les en-têtes définis à l’étape 3.

## Migrer l’historique depuis GitHub Pages

L’historique est attaché à l’adresse du site dans chaque navigateur. Depuis GitHub Pages, ouvrez **Historique → Exporter l’historique**. Sur le site hébergé sur le VPS, utilisez **Historique → Importer une sauvegarde** et choisissez le fichier JSON. Cette opération transfère les parties terminées et leurs statistiques. [Stockage par origine](https://developer.mozilla.org/fr/docs/Web/API/Window/localStorage)

## Publier une mise à jour ou revenir en arrière

Pour une mise à jour, refaites l’archive, l’envoi et l’extraction décrits à l’étape 2. L’adresse du site et le certificat restent valables. Pour revenir à une publication précédente, listez les dossiers, choisissez celui à restaurer puis remplacez `release-XXXXXXXX` par son nom.

```bash
ls -lt /var/www/darts-master/releases
sudo ln -sfnT /var/www/darts-master/releases/release-XXXXXXXX /var/www/darts-master/current
```
