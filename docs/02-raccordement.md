# W04 — La réception du raccordement

> Écrit le 07/12/2026, à la livraison du lot. Il dit ce qui est en place, ce qui ne l'est pas
> encore et pourquoi, et les deux points qu'il faut reprendre avec le Desktop.
>
> Le contrat que ce code met en œuvre est
> [`socafweigh-contracts/contracts/Mywebpesee/contrat-raccordement.md`](../../socafweigh-contracts/contracts/Mywebpesee/contrat-raccordement.md).
> La cartographie qui l'a précédé est en [01-identite-serveur.md](01-identite-serveur.md).

## 1. Ce qui est livré

| Route | Rend |
|---|---|
| `POST /api/raccordement` | Le `code_poste`, une seule fois · `201`, ou `200` en rejeu |
| `POST /api/raccordement/mise-a-jour` | Un code neuf (`type: raccordement`, `201`) ou la licence rafraîchie (`type: licence`, `200`) |

Les deux sont **publiques** au pare-feu, et c'est tout leur objet : un poste neuf n'a aucune
identité à présenter. Ce qui les protège est la signature Ed25519 de sa licence, vérifiée avec la
clé publique de la configuration, plus un limiteur de 30 tentatives par quart d'heure et par
adresse.

Les pièces, et ce que chacune porte :

| Fichier | Rôle |
|---|---|
| `src/Domain/Licence/LicenceVerifier.php` | Le seul endroit qui touche à de la cryptographie. Vérifie `SW1` et `SW2`, rend un `Licence` |
| `src/Domain/Licence/Licence.php` | Le contenu d'une licence **dont la signature a déjà été vérifiée**. Pas de setter, à dessein |
| `src/Domain/Raccordement/RaccordementService.php` | Tout le flux : contrôles, rapprochements, écritures, en une transaction |
| `src/Domain/Raccordement/Refus.php` | Les dix-huit motifs du contrat : code stable, phrase française affichable telle quelle |
| `src/Domain/Raccordement/CodePoste.php` | Le badge et son empreinte SHA-256 |
| `src/Entity/Poste.php` | L'ordinateur raccordé, sa licence, sa formule, son échéance, son statut |
| `src/Controller/RaccordementController.php` | Lit le corps, appelle le service, met en forme le refus. Rien d'autre |

**Rien n'a changé dans la synchronisation.** `SynchronisationController` n'a pas une ligne de moins
ni de plus : le poste WinDev garde `login_check`, et le compte machine reste la seule identité qui
entre. C'était la condition posée en W02, elle est tenue.

## 2. Les trois décisions que le code incarne

**Le site créé engendre son compte machine**, par `CompteMachineService::creer()`, exactement comme
la déclaration d'un pont bascule depuis le web. Le mot de passe est engendré, haché, enregistré —
et **rendu nulle part**. C'est ce qui empêche un poste déclassé en Basic de contourner le contrôle
de formule en repassant par `login_check` : il ne connaît pas le mot de passe, et le serveur ne le
lui donnera pas.

**L'idempotence repose sur `installation_id`**, tenue par un index unique. Une réponse perdue fait
réessayer le poste, qui retombe sur sa propre ligne et reçoit `deja_raccorde: true`. Le code, lui,
n'est pas redonné : le serveur ne l'a plus, il n'en garde qu'une empreinte.

**Le fondateur reçoit un mot de passe aléatoire, jamais communiqué**, plutôt qu'une colonne rendue
nullable. La question était ouverte en W01 : rendre `password` nullable obligeait à défendre
partout ailleurs un compte « sans mot de passe » qui pourrait ouvrir une session. Un mot de passe
que personne ne connaît ne se défend nulle part.

## 3. Ce qui n'est pas dans ce lot

- **L'invitation du fondateur, c'est W05** — « Comptes web : inviter le fondateur et gérer le
  deuxième poste », qui a W04 pour prérequis et dont le créneau est le 7 décembre après-midi. Le
  compte fondateur est bien créé ici, avec son rôle et sa marque, mais aucun courriel ne part. La
  réponse le **dit** — `invitation: {envoyee: false}` — au lieu de l'annoncer envoyée : un `true`
  sans courriel ferait attendre à l'exploitant un message qui n'arrive jamais. W05 n'a qu'à remplir
  `RaccordementService::invitation()`.
- **`POST /api/poste/jeton` n'appartient à aucun lot**, et c'est un trou du planning, pas un choix :
  W04 s'arrête à la réception, W06 ne développe rien — il prépare le serveur de recette et contrôle
  les prérequis — et W14 suppose la route livrée. Or sans elle un poste raccordé détient son
  `code_poste` sans pouvoir l'échanger contre un jeton : **la recette commune D07 / W14 est bloquée
  tant qu'elle n'existe pas.** Le travail est court et la matière est déjà là :
  `Poste::peutSynchroniser()` porte le contrôle entier — actif, formule Pro ou Cloud, licence non
  échue — et `PosteRepository::findParEmpreinte()` fait la recherche. Reste à signer le jeton du
  compte machine du site, ce que `login_check` fait déjà pour le parc WinDev.
- **La révocation depuis le CRM** reste la dernière décision ouverte du contrat. En attendant, la
  liste des revendeurs révoqués est vide dans `services.yaml`, et la seule coupure disponible est
  l'échéance de la licence.

## 4. Les tests

`tests/Raccordement/RaccordementTest.php` — 24 cas, sur une base vraie et vierge. Ils couvrent la
création complète, le rejeu, les sept refus de licence, l'ordre des contrôles, le code de site pris
par un voisin, l'adresse déjà prise, la licence de revendeur, et les six chemins de la mise à jour.

`tests/Raccordement/Licences.php` fabrique les licences signées, avec une paire **de test** dont la
publique est dans `.env.test`. C'est volontaire : dépendre du titre de recette (lot L02) rendrait
ces cas injouables tant qu'il n'est pas livré, or ce sont eux qui disent si la route marche.

## 5. Deux points à reprendre avec le Desktop

**Un poste réinstallé de zéro n'a plus de chemin.** Un ordinateur dont Windows est refait perd son
`installation_id` — base et registre partent ensemble — mais garde sa machine et sa licence. Il
arrive donc sur `/api/raccordement` avec une installation inconnue et une licence déjà portée par
son propre poste, resté actif : il est refusé en `licence_deja_utilisee`, et la mise à jour ne peut
pas le secourir puisqu'elle le cherche par l'`installation_id` qu'il vient de perdre. Le contrat ne
prévoit rien pour ce cas. Deux voies : retrouver le poste par `machine` + licence quand
l'installation est inconnue, ou le laisser au siège. À trancher avant la mise en service, pas
pendant.

**Le format du bloc `poste`.** Le Desktop a poussé un `poste.instalation_id` dans un seul de ses
exemples, avec un `l` manquant. La valeur arrêtée est `poste.id`, et c'est elle que le serveur rend.
