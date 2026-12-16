# GEO Optimizer — WordPress Adapter (`metabolism/geo-optimizer`)

Adaptateur WordPress léger en **PSR-4 (`GeoOptimizer\`)** branché sur le moteur agnostique **`metabolism/geo-optimizer-core`** (`GeoOptimizer\Core\`).

## Dépendances & Architecture

* **`composer.json` :** requiert uniquement `"metabolism/geo-optimizer-core": "^1.0"` (zéro dépendance Guzzle/AWS en front-office pour éviter tout conflit avec Symfony).
* **Lazy-loading AWS géré par le Core :** `aws/aws-sdk-php` est isolé dans `lib/aws/` au sein de `metabolism/geo-optimizer-core` et chargé à la demande par `Core\Provider\AwsProvider`.
* **`src/` :** hooks WordPress, rendu Gutenberg/ACF, métadonnées Yoast SEO, quarantaine *Human-in-the-Loop*, routage `.md` & `/llms.txt`, écrans d'administration et ES Modules Vanilla JS (`public/js/*.js`).

## Installation

```bash
composer install --no-dev -o
```

## Tests unitaires CLI

```bash
composer test
```
