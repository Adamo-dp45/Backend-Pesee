# W01 — L'identité côté serveur, et l'accès technique du poste

> Cartographie de l'existant, écrite le 02/12/2026 pour servir de base à W02 (contrat de
> raccordement), W04 (réception de l'inscription initiée par SocafWeigh) et W06 (envoi avec
> l'accès issu du raccordement).
>
> Elle ne propose rien : elle dit ce que le serveur sait déjà faire, sous quelles contraintes, et
> où le chemin cible s'arrête aujourd'hui. Les décisions sont listées en fin de document.

## 1. Les quatre objets qu'un raccordement doit poser

| Objet | Ce que c'est | Identifiant lisible | Créé aujourd'hui par |
|---|---|---|---|
| `Entreprise` | Le client. Porte les trois caisses et tout le référentiel | `codeentreprise` | `POST /api/register` |
| Fondateur (`User`) | Le premier administrateur, marqué `fondateur = true` | `email` | `POST /api/register`, dans la même transaction |
| `Site` | Le pont bascule. Porte ses deux caisses et ses pesées | `code` | `POST /api/sites` |
| Compte machine (`User`) | L'identité du logiciel de pesée, rôle `ROLE_SITE` | `email` dérivé du code site | `SiteProcessor`, à la création du site |

Les quatre existent. Ce qui manque n'est pas la fabrication, c'est le chemin qui permettrait au
poste de la demander lui-même — voir §6.

## 2. Les identifiants, un par un

**`entreprise.codeentreprise`** — `^[A-Za-z0-9]{2,20}$`, mis en majuscules et détouré par le
setter. Qui rapproche une entreprise doit donc comparer sur la forme normalisée, pas sur la saisie.

**`user.email`** — l'identifiant d'authentification, humains et machines confondus. Un compte
machine occupe donc une adresse au même titre qu'une personne.

**`site.code`** — 2 à 50 caractères, majuscules et détouré lui aussi. Modifiable après coup, et
c'est ce qui rend le reste subtil : c'est la clé de rapprochement avec le poste, et une pesée dont
le `code` diverge de celui du site est refusée (`SynchronisationService`, ligne 85).

**L'identifiant du compte machine** — `strtolower(code)@poste.webpesee.local`, composé **à la
création seulement**. S'il est déjà pris, il est suffixé `-2` … `-99`. Il n'est **jamais**
recomposé ensuite : renommer un site ne déplace pas l'adresse de son poste, et l'écran rend
toujours celle que le compte porte vraiment (`CompteMachineService::identifiantDe()`), pas celle
qu'on recalculerait. C'est volontaire et il ne faut pas le défaire : la recomposition coupait un
poste en service sans rien dire.

**`operation.codesecret`** — `codesite_refDesktop_codepesee`, la clé d'idempotence d'une pesée.
Elle existe déjà, elle est unique en base, et c'est elle qui tient la promesse « un envoi rejoué ne
crée pas de doublon ».

## 3. Les contraintes d'unicité réellement posées en base

| Index | Table et colonnes | Portée |
|---|---|---|
| `uniq_entreprise_code` | `entreprise (codeentreprise)` | **globale** |
| `uniq_user_email` | `user (email)` | **globale** |
| `uniq_site_code` | `site (code)` | **globale**, et non par entreprise |
| `UNIQ_…D6BED4E3` | `user (site_machine_id)` | un seul compte machine par site |
| `uniq_operation_codesecret` | `operation (codesecret)` | globale |

Deux choses à retenir avant d'écrire le raccordement :

- **Le code d'un pont bascule est unique sur tout le serveur.** Deux entreprises ne peuvent pas
  déclarer chacune un site `SITE01`. Un poste qui propose son code local se heurtera donc au code
  d'un client voisin, et le message d'erreur parlera d'un objet qu'il n'a pas le droit de voir.
- **Ces index ignorent la corbeille.** `deletedAt` ne les concerne pas : une adresse tenue par un
  compte supprimé reste tenue. C'est l'inverse des référentiels (`UniqueParEntreprise`,
  `UniqueParSite`), qui eux ne jugent que les lignes vivantes.

## 4. Les rôles existants

| Rôle | Ce qu'il fait | Dans `Droits::TABLE` |
|---|---|---|
| `ROLE_SUPER_ADMIN` | Provisionne les entreprises, met les postes en service | oui |
| `ROLE_ADMIN` | Gère son entreprise : sites, comptes, référentiels, argent | oui |
| `ROLE_AGENT` | Consulte toute l'entreprise, gère les opérateurs | oui |
| `ROLE_OPERATEUR` | Tient la caisse de ses sites, paie les planteurs | oui |
| `ROLE_SITE` | Compte machine du pont bascule | **non, et c'est voulu** |

`ROLE_SITE` est absent de la table : le voter ne lui accorde donc rien, et `/me` lui renvoie une
liste de droits vide. Il n'accède qu'à ce qu'un `#[IsGranted('ROLE_SITE')]` lui ouvre
explicitement, c'est-à-dire aujourd'hui le seul `SynchronisationController`. C'est le mécanisme que
W02 doit préserver en l'état : le poste reste hors de la table des droits humains.

Deux conséquences pour le lot en cours :

- Seul le super administrateur porte `CREER` sur `Entreprise` et sur `Site`. L'administrateur du
  client, lui, ne peut pas déclarer un pont bascule.
- Le périmètre d'un compte machine est déjà réduit à son seul site (`Perimetre::siteIds()` renvoie
  `[siteMachine]`), sans que rien d'autre n'ait à le redire.

## 5. Ce qui est réutilisable derrière `RegisterProcessor` et `SiteProcessor`

**`RegisterProcessor`** — crée l'entreprise et son fondateur dans **une seule transaction**, et
refuse en `409` l'e-mail déjà pris puis le code entreprise déjà pris, chacun avec son message.
L'essentiel est réutilisable tel quel. Deux réserves :

- la logique est dans le processor, pas dans un service : la réemployer depuis un autre point
  d'entrée demande de l'en extraire ;
- elle exige un **mot de passe en entrée** (`RegisterInput::$motDePasse`, et `user.password` n'est
  pas nullable en base). Un fondateur créé par le poste n'en a pas. Il faudra soit un mot de passe
  jetable immédiatement invalidé, soit rendre la colonne nullable — à trancher en W05.

**`SiteProcessor`** — vérifie l'entreprise, marque l'auteur, appelle `CompteMachineService::creer()`
puis pose les trois champs non persistés que la réponse rend **une seule fois** :
`identifiantMachine`, `motDePasseMachine`, `configuration`. Réutilisable sans réserve.

**`CompteMachineService`** — la pièce la plus proche de la cible, et celle à ne pas réécrire :
`creer()`, `regenerer()`, `identifiantDe()`, `identifiantLibre()` (les suffixes `-2` … `-99`),
`configuration()` (le contenu du fichier déposé sur le poste : url, login, mot de passe, code et
libellé du site) et un mot de passe de 24 caractères sans caractères confondables.

**Le lien à usage unique** — `PasswordResetToken` + `MotDePasseOublieProcessor` +
`MailerService::motDePasseOublie()`. Le mécanisme d'invitation existe donc déjà en substance :
jeton de 32 octets, **une heure** de validité, les demandes précédentes périmées, réponse `202`
indifférenciée pour ne pas énumérer les comptes, limiteur par IP. Deux adaptations pour W05 : la
durée (une heure convient à un oubli, pas à une invitation) et le fait que le processor **refuse un
compte machine** — ce qui est juste, mais qu'il faudra ne pas copier sans y penser.

**`UserChecker`** — refuse à la connexion le compte suspendu et l'entreprise désactivée. Il ne teste
pas le site bloqué, volontairement : un poste doit pouvoir obtenir son jeton, c'est la
synchronisation qui refuse ses pesées (`SynchronisationService::resoudreSite()`).

## 6. Où le chemin s'arrête aujourd'hui

1. **Aucun point d'entrée n'est ouvert au poste.** `/api/register` exige `CREER` sur `Entreprise`,
   `POST /api/sites` exige `CREER` sur `Site` : les deux sont réservés au super administrateur, et
   `/register` a été explicitement retiré de `PUBLIC_ACCESS` dans `security.yaml`. Un poste tout
   neuf n'a aucune identité à présenter — c'est précisément ce que W04 doit créer.
2. **Rien ne porte la référence de commande SOCAF.** `Entreprise` n'a ni champ de référence
   externe, ni date de souscription. Or le rejeu décrit dans l'onglet *Parcours* — « une opération
   serveur retrouve cette référence et reprend en cas de panne » — a besoin d'une clé stable qui
   vienne de la licence signée, comme `codesecret` l'est pour une pesée.
3. **Aucune notion de formule n'existe.** Ni entité, ni colonne, ni droit dérivé : `Droits::TABLE`
   croise rôle et ressource, pas formule, rôle et ressource. W06 demande que Basic n'ait pas le
   droit d'envoyer et que Pro ou Cloud l'aient ; aujourd'hui tout compte `ROLE_SITE` valide passe.
4. **Les identifiants du poste se recopient à la main.** La réponse les rend une fois, l'installateur
   les écrit dans le fichier de configuration. La cible (*Parcours*, étape 3) veut un code à usage
   unique échangé entre le poste et le serveur, le poste conservant ses accès dans le coffre du
   système.
5. **L'invitation du fondateur n'existe pas** comme geste : seul l'oubli de mot de passe est
   exposé, et il est public et limité par IP.

## 7. Ce que W02 doit trancher

- ~~**La portée de l'unicité du code site**~~ — **tranché le 03/12** : elle reste globale, et le
  code est **engendré par le Desktop**, qui en garantit l'unicité sur tout le parc. Le serveur
  l'enregistre tel quel, ne le renomme jamais, et refuse le raccordement si le code est déjà pris.
  L'index `uniq_site_code` n'est donc plus l'attributeur du code, il en est le garde-fou. Reste à
  vérifier que le Desktop l'engendre **en majuscules** : le setter de l'entité les impose, et la
  synchronisation compare caractère pour caractère.
- **Où vit la formule** : lue à chaque appel dans un droit signé présenté par le poste, ou
  enregistrée sur l'entreprise au raccordement puis actualisée ? La première tient la promesse
  « hors ligne », la seconde est la seule qui permette un retour à Basic côté serveur (W13).
- **Quelle clé rend le raccordement idempotent** : la référence de commande signée, le code machine
  du poste, ou les deux ? C'est elle qui décide si un second appel retourne les mêmes références.
- **Ce que le poste transmet de l'entreprise** : son nom et son code locaux, ou seulement la
  référence signée, le serveur lisant le reste du registre des émissions.
