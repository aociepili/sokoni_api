# Mettre l'API en ligne

Pour la personne qui installe et entretient le serveur. Dans les exemples, l'API est sur `https://api.exemple.com`,
le frontend sur `https://app.exemple.com`, et le projet dans `/var/www/duka-api`.

## 1. Le serveur

- **PHP 8.1 ou plus**, avec l'extension `pdo_mysql`
- **MariaDB 10.4 ou plus**. L'API est testée avec MariaDB 10.4 ; avec MySQL 8, faites d'abord un essai complet
- **Apache** avec `mod_rewrite`, `mod_setenvif`, `mod_headers`, et `AllowOverride All` sur le dossier
- Un nom de domaine et un **certificat HTTPS** (Let's Encrypt est gratuit)

**Avec Nginx**, le fichier `.htaccess` n'est pas lu : le `.env` et ses mots de passe seraient visibles de tous. Il faut
d'abord traduire ses règles dans la configuration de Nginx. Le contrôle de l'étape 6 le détecte.

```apache
<VirtualHost *:80>
    ServerName api.exemple.com
    Redirect permanent / https://api.exemple.com/
</VirtualHost>

<VirtualHost *:443>
    ServerName api.exemple.com
    DocumentRoot /var/www/duka-api
    SSLEngine on
    SSLCertificateFile    /etc/letsencrypt/live/api.exemple.com/fullchain.pem
    SSLCertificateKeyFile /etc/letsencrypt/live/api.exemple.com/privkey.pem
    Header always set Strict-Transport-Security "max-age=31536000"

    <Directory /var/www/duka-api>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

**Derrière un proxy ou Cloudflare**, tous les visiteurs semblent avoir la même adresse IP, et 30 erreurs de mot de passe
bloqueraient tout le monde pendant 15 minutes. Configurez `mod_remoteip` pour retrouver la vraie adresse.

## 2. Les fichiers

Copiez le projet sans `.env`, `.git` ni `docs`, puis :

```
composer install --no-dev --optimize-autoloader
chown -R root:www-data /var/www/duka-api
chmod -R u=rwX,g=rX,o= /var/www/duka-api
chmod -R g+w /var/www/duka-api/public/img
```

`www-data` est l'utilisateur d'Apache sur Debian et Ubuntu. Il lit tout, mais n'écrit que dans `public/img`.

## 3. La base de données

La structure s'installe avec un compte administrateur ; l'API utilise ensuite un compte limité, qui ne peut ni créer
ni supprimer de table.

```
mysql -u root -p < database/schema.sql
```

```sql
CREATE USER 'duka_api'@'localhost' IDENTIFIED BY 'un-long-mot-de-passe-aleatoire';
GRANT SELECT, INSERT, UPDATE, DELETE ON duka_app_bd.* TO 'duka_api'@'localhost';
```

## 4. Le fichier .env

```
cp .env.example .env
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
chown root:www-data .env
chmod 640 .env
```

```
APP_ENV=production
DB_HOST=localhost
DB_PORT=3306
DB_NAME=duka_app_bd
DB_USER=duka_api
DB_PASS=un-long-mot-de-passe-aleatoire
JWT_SECRET=la-valeur-affichée-par-la-commande
CORS_ORIGINS=https://app.exemple.com
```

- Créez une **nouvelle** clé `JWT_SECRET` : ne reprenez pas celle de votre ordinateur. La changer déconnecte tout le monde.
- `CORS_ORIGINS` : l'adresse exacte du frontend, sans `/` à la fin.

## 5. La première boutique

```
php database/seed.php "Ma boutique" CODE identifiant CDF
```

Le mot de passe s'affiche une seule fois : changez-le à la première connexion. Réglez ensuite avec `shop/update` le fuseau
horaire (`Africa/Kinshasa` par défaut, `Africa/Lubumbashi` pour l'est), le numéro fiscal et la TVA, puis
enregistrez le taux du dollar.

N'importez pas la base de votre ordinateur si elle contient des essais.

## 6. Le contrôle

```
php database/verifier.php https://api.exemple.com
```

Il vérifie le serveur, le `.env`, la structure de la base, puis le site vu de l'extérieur : fichiers protégés, HTTPS,
token transmis, origines refusées. **Ne donnez pas l'adresse aux utilisateurs tant qu'il reste une erreur.**

## 7. Les sauvegardes

À mettre en place **avant** la première vraie vente. Dans `/root/.my.cnf` (`chmod 600`) :

```
[client]
user=root
password=...
```

Dans `/etc/cron.d/duka`, chaque nuit à 2 h, avec 30 jours gardés :

```
0 2 * * * root mysqldump --single-transaction --default-character-set=utf8mb4 duka_app_bd | gzip > /var/backups/duka/bd_$(date +\%F).sql.gz
15 2 * * * root tar -czf /var/backups/duka/img_$(date +\%F).tar.gz -C /var/www/duka-api public/img
30 2 * * * root find /var/backups/duka -type f -mtime +30 -delete
```

- Créez d'abord le dossier : `mkdir -p /var/backups/duka && chmod 700 /var/backups/duka`.
- Copiez aussi les sauvegardes **hors du serveur** : s'il tombe en panne, elles tombent avec lui.
- Essayez une restauration dans une base de test, une fois au début puis de temps en temps :

```
mysql -e "CREATE DATABASE duka_test"
gunzip -c /var/backups/duka/bd_2026-12-28.sql.gz | mysql --default-character-set=utf8mb4 duka_test
```

## 8. Les mises à jour

1. Faire une sauvegarde de la base.
2. Copier les nouveaux fichiers, sans toucher à `.env` ni à `public/img/products`.
3. Appliquer, avec le compte administrateur et dans l'ordre, les **nouveaux** fichiers de `database/migrations/`.
   Ne les appliquez pas après une première installation : `schema.sql` les contient déjà.
4. Lancer `php database/seed.php` (nouvelles permissions), puis `php database/verifier.php https://api.exemple.com`.

## 9. Surveiller

- Les erreurs de l'API sont dans le journal d'erreurs d'Apache ou de PHP, jamais dans les réponses.
- Une adresse IP est bloquée 15 minutes après 5 erreurs sur un compte, ou 30 au total. Pour débloquer tout de suite :
  `DELETE FROM login_attempts;`
- Un compte compromis : `user/updatePassword` ou `user/desactive` ferme ses sessions immédiatement.
