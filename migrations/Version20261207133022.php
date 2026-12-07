<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/*
    - Le poste de pesée raccordé : l'ordinateur qui parle, et sous quelle licence. C'est la pièce
      qui manquait au modèle — le client, le pont bascule et le compte machine existaient déjà.

    - Deux index uniques, et chacun porte une règle :
        · 'uniq_poste_installation' tient l'idempotence du raccordement. Un poste qui réessaie après
          une réponse perdue retombe sur sa propre ligne au lieu d'en créer une seconde ;
        · 'uniq_poste_empreinte' garantit qu'un code de poste ne désigne qu'un poste. La colonne ne
          porte QUE l'empreinte SHA-256 : le code en clair n'entre jamais en base.

    - Aucune donnée à reprendre : le parc WinDev déployé ne passe pas par le raccordement, il garde
      son fichier de configuration et 'login_check'. La table naît donc vide, et le 'down()' la
      supprime sans rien perdre.
*/
final class Version20261207133022 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Raccordement : la table des postes de pesée, leur licence et l\'empreinte de leur code';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE poste (created_at DATETIME DEFAULT NULL, updated_at DATETIME DEFAULT NULL, deleted_at DATETIME DEFAULT NULL, created_by INT DEFAULT NULL, updated_by INT DEFAULT NULL, deleted_by INT DEFAULT NULL, id INT AUTO_INCREMENT NOT NULL, installation_id VARCHAR(64) NOT NULL, machine VARCHAR(64) NOT NULL, empreinte_code VARCHAR(64) NOT NULL, licence_id VARCHAR(64) NOT NULL, licence_emise_le DATE NOT NULL, formule VARCHAR(20) NOT NULL, echeance DATE DEFAULT NULL, statut VARCHAR(20) NOT NULL, dernier_jeton_at DATETIME DEFAULT NULL, site_id INT NOT NULL, INDEX IDX_7C890FABF6BD1646 (site_id), INDEX idx_poste_licence (licence_id), UNIQUE INDEX uniq_poste_installation (installation_id), UNIQUE INDEX uniq_poste_empreinte (empreinte_code), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE poste ADD CONSTRAINT FK_7C890FABF6BD1646 FOREIGN KEY (site_id) REFERENCES site (id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE poste DROP FOREIGN KEY FK_7C890FABF6BD1646');
        $this->addSql('DROP TABLE poste');
    }
}
