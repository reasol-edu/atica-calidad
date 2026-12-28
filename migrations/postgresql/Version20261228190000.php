<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Un único circuito de aprobación para todos los documentos (PostgreSQL): los pasos de una versión (approval_step) y de una carpeta
 * (folder_approval_step), con sus perfiles, en lugar de los perfiles de revisión de la carpeta (folder_review_profile), los pasos de las
 * entregas rellenadas (form_approval_step) y «Revisado por» (document_revision_check).
 *
 * Lo decidido conserva sus personas y sus fechas, y lo pendiente queda en el paso que le tocaba, con las mismas personas. Las versiones
 * ya aprobadas o rechazadas por la carpeta no reciben pasos: quién y cuándo sigue en la propia versión.
 *
 * Bajarla pierde lo que antes no existía: las revisiones previas de las carpetas y, de un paso con varios perfiles, todos menos uno.
 */
final class Version20261228190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Un único circuito de aprobación para todos los documentos: pasos de cada versión y de cada carpeta (PostgreSQL). Al bajarla se pierden las revisiones previas de las carpetas';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Esta migración sólo puede ejecutarse en PostgreSQL.');

        $this->addSql('CREATE TABLE folder_approval_step (id UUID NOT NULL, position INT NOT NULL, type VARCHAR(10) NOT NULL, name VARCHAR(255) NOT NULL, element_scoped BOOLEAN NOT NULL, preparer_decides BOOLEAN NOT NULL, folder_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uq_folder_approval_step_position ON folder_approval_step (folder_id, position)');
        $this->addSql('CREATE INDEX IDX_737EDDBA162CB942 ON folder_approval_step (folder_id)');
        $this->addSql('ALTER TABLE folder_approval_step ADD CONSTRAINT FK_737EDDBA162CB942 FOREIGN KEY (folder_id) REFERENCES folder (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('CREATE TABLE folder_approver (id UUID NOT NULL, folder_id UUID NOT NULL, step_id UUID NOT NULL, specific_profile_id UUID NOT NULL, list_item_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uq_folder_approver ON folder_approver (step_id, specific_profile_id, list_item_id)');
        $this->addSql('CREATE INDEX IDX_4136CEA6162CB942 ON folder_approver (folder_id)');
        $this->addSql('CREATE INDEX IDX_4136CEA673B21E9C ON folder_approver (step_id)');
        $this->addSql('CREATE INDEX IDX_4136CEA6DF5533E ON folder_approver (specific_profile_id)');
        $this->addSql('CREATE INDEX IDX_4136CEA6CE208F53 ON folder_approver (list_item_id)');
        $this->addSql('ALTER TABLE folder_approver ADD CONSTRAINT FK_4136CEA6162CB942 FOREIGN KEY (folder_id) REFERENCES folder (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE folder_approver ADD CONSTRAINT FK_4136CEA673B21E9C FOREIGN KEY (step_id) REFERENCES folder_approval_step (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE folder_approver ADD CONSTRAINT FK_4136CEA6DF5533E FOREIGN KEY (specific_profile_id) REFERENCES specific_profile (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE folder_approver ADD CONSTRAINT FK_4136CEA6CE208F53 FOREIGN KEY (list_item_id) REFERENCES list_item (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('CREATE TABLE approval_step (id UUID NOT NULL, position INT NOT NULL, type VARCHAR(10) NOT NULL, name VARCHAR(255) NOT NULL, state VARCHAR(10) NOT NULL, decided_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, note TEXT DEFAULT NULL, element_scoped BOOLEAN NOT NULL, preparer_decides BOOLEAN NOT NULL, added BOOLEAN NOT NULL, turn INT NOT NULL, revision_id UUID NOT NULL, decided_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uq_approval_step_position ON approval_step (revision_id, position)');
        $this->addSql('CREATE INDEX IDX_9769E4D31DFA7C8F ON approval_step (revision_id)');
        $this->addSql('CREATE INDEX IDX_9769E4D3E26B496B ON approval_step (decided_by_id)');
        $this->addSql('ALTER TABLE approval_step ADD CONSTRAINT FK_9769E4D31DFA7C8F FOREIGN KEY (revision_id) REFERENCES document_revision (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE approval_step ADD CONSTRAINT FK_9769E4D3E26B496B FOREIGN KEY (decided_by_id) REFERENCES teacher (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE TABLE approval_step_profile (id UUID NOT NULL, limited BOOLEAN NOT NULL, step_id UUID NOT NULL, specific_profile_id UUID DEFAULT NULL, list_item_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_C6BF1D1B73B21E9C ON approval_step_profile (step_id)');
        $this->addSql('CREATE INDEX IDX_C6BF1D1BDF5533E ON approval_step_profile (specific_profile_id)');
        $this->addSql('CREATE INDEX IDX_C6BF1D1BCE208F53 ON approval_step_profile (list_item_id)');
        $this->addSql('ALTER TABLE approval_step_profile ADD CONSTRAINT FK_C6BF1D1B73B21E9C FOREIGN KEY (step_id) REFERENCES approval_step (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE approval_step_profile ADD CONSTRAINT FK_C6BF1D1BDF5533E FOREIGN KEY (specific_profile_id) REFERENCES specific_profile (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE approval_step_profile ADD CONSTRAINT FK_C6BF1D1BCE208F53 FOREIGN KEY (list_item_id) REFERENCES list_item (id) ON DELETE SET NULL NOT DEFERRABLE');

        // The people who approved what came into a folder: the one step of its circuit, with the id of the folder.
        $this->addSql("INSERT INTO folder_approval_step (id, position, type, name, element_scoped, preparer_decides, folder_id) SELECT f.id, 1, 'approve', '', FALSE, TRUE, f.id FROM folder f WHERE EXISTS (SELECT 1 FROM folder_review_profile rp WHERE rp.folder_id = f.id)");
        $this->addSql('INSERT INTO folder_approver (id, folder_id, step_id, specific_profile_id, list_item_id) SELECT rp.id, rp.folder_id, rp.folder_id, rp.specific_profile_id, rp.list_item_id FROM folder_review_profile rp');

        // The chains of the deliveries, as they are: the last step approves and the ones before it review.
        $this->addSql("INSERT INTO approval_step (id, position, type, name, state, decided_at, note, element_scoped, preparer_decides, added, turn, revision_id, decided_by_id) SELECT s.id, s.position, CASE WHEN EXISTS (SELECT 1 FROM form_approval_step n WHERE n.revision_id = s.revision_id AND n.position > s.position) THEN 'review' ELSE 'approve' END, s.name, s.state, s.decided_at, s.note, s.element_scoped, TRUE, FALSE, 0, fr.revision_id, s.decided_by_id FROM form_approval_step s INNER JOIN form_submission_revision fr ON fr.id = s.revision_id");
        $this->addSql('INSERT INTO approval_step_profile (id, limited, step_id, specific_profile_id, list_item_id) SELECT s.id, FALSE, s.id, s.profile_id, NULL FROM form_approval_step s WHERE s.profile_id IS NOT NULL');

        // «Revisado por»: a review before the approval, decided already or still waiting.
        $this->addSql("INSERT INTO approval_step (id, position, type, name, state, decided_at, note, element_scoped, preparer_decides, added, turn, revision_id, decided_by_id) SELECT c.id, 1, 'review', '', CASE WHEN c.confirmed_at IS NOT NULL THEN 'approved' WHEN c.checked_by_id IS NOT NULL THEN 'rejected' WHEN r.pending_review = TRUE THEN 'pending' ELSE 'cancelled' END, c.confirmed_at, NULL, FALSE, FALSE, TRUE, 0, c.revision_id, c.checked_by_id FROM document_revision_check c INNER JOIN document_revision r ON r.id = c.revision_id");
        $this->addSql('INSERT INTO approval_step_profile (id, limited, step_id, specific_profile_id, list_item_id) SELECT c.id, c.limited, c.id, c.profile_id, c.list_item_id FROM document_revision_check c');

        // What waits for the folder to approve it: a step with the people the folder has now, its turn come unless somebody has to review it
        // first. In a folder that asks nobody any more it is left without people: whoever manages the folder decides it.
        $this->addSql("INSERT INTO approval_step (id, position, type, name, state, decided_at, note, element_scoped, preparer_decides, added, turn, revision_id, decided_by_id) SELECT r.id, 1 + COALESCE((SELECT MAX(b.position) FROM approval_step b WHERE b.revision_id = r.id), 0), 'approve', '', CASE WHEN EXISTS (SELECT 1 FROM document_revision_check c WHERE c.revision_id = r.id AND c.confirmed_at IS NULL) THEN 'waiting' ELSE 'pending' END, NULL, NULL, FALSE, TRUE, FALSE, 0, r.id, NULL FROM document_revision r INNER JOIN document d ON d.id = r.document_id WHERE r.pending_review = TRUE AND NOT EXISTS (SELECT 1 FROM form_submission_revision fr INNER JOIN form_approval_step s ON s.revision_id = fr.id WHERE fr.revision_id = r.id AND s.state = 'pending') AND (EXISTS (SELECT 1 FROM folder_review_profile rp WHERE rp.folder_id = d.folder_id) OR NOT EXISTS (SELECT 1 FROM document_revision_check c WHERE c.revision_id = r.id AND c.confirmed_at IS NULL))");
        $this->addSql('INSERT INTO approval_step_profile (id, limited, step_id, specific_profile_id, list_item_id) SELECT gen_random_uuid(), CASE WHEN rp.list_item_id IS NULL THEN FALSE ELSE TRUE END, r.id, rp.specific_profile_id, rp.list_item_id FROM document_revision r INNER JOIN approval_step s ON s.id = r.id INNER JOIN document d ON d.id = r.document_id INNER JOIN folder_review_profile rp ON rp.folder_id = d.folder_id');

        $this->addSql('DROP TABLE form_approval_step');
        $this->addSql('DROP TABLE document_revision_check');
        $this->addSql('DROP TABLE folder_review_profile');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'Esta migración sólo puede ejecutarse en PostgreSQL.');

        $this->addSql('CREATE TABLE folder_review_profile (id UUID NOT NULL, folder_id UUID NOT NULL, specific_profile_id UUID NOT NULL, list_item_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uq_folder_review_profile ON folder_review_profile (folder_id, specific_profile_id, list_item_id)');
        $this->addSql('CREATE INDEX IDX_2E33D03D162CB942 ON folder_review_profile (folder_id)');
        $this->addSql('CREATE INDEX IDX_2E33D03DDF5533E ON folder_review_profile (specific_profile_id)');
        $this->addSql('CREATE INDEX IDX_2E33D03DCE208F53 ON folder_review_profile (list_item_id)');
        $this->addSql('ALTER TABLE folder_review_profile ADD CONSTRAINT FK_2E33D03D162CB942 FOREIGN KEY (folder_id) REFERENCES folder (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE folder_review_profile ADD CONSTRAINT FK_2E33D03DDF5533E FOREIGN KEY (specific_profile_id) REFERENCES specific_profile (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE folder_review_profile ADD CONSTRAINT FK_2E33D03DCE208F53 FOREIGN KEY (list_item_id) REFERENCES list_item (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('CREATE TABLE form_approval_step (id UUID NOT NULL, position INT NOT NULL, name VARCHAR(255) NOT NULL, state VARCHAR(10) NOT NULL, decided_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, note TEXT DEFAULT NULL, revision_id UUID NOT NULL, profile_id UUID DEFAULT NULL, decided_by_id UUID DEFAULT NULL, element_scoped BOOLEAN DEFAULT false NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uq_form_approval_step_position ON form_approval_step (revision_id, position)');
        $this->addSql('CREATE INDEX IDX_34BFA3EC1DFA7C8F ON form_approval_step (revision_id)');
        $this->addSql('CREATE INDEX IDX_34BFA3ECCCFA12B8 ON form_approval_step (profile_id)');
        $this->addSql('CREATE INDEX IDX_34BFA3ECE26B496B ON form_approval_step (decided_by_id)');
        $this->addSql('ALTER TABLE form_approval_step ADD CONSTRAINT FK_34BFA3EC1DFA7C8F FOREIGN KEY (revision_id) REFERENCES form_submission_revision (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE form_approval_step ADD CONSTRAINT FK_34BFA3ECCCFA12B8 FOREIGN KEY (profile_id) REFERENCES specific_profile (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE form_approval_step ADD CONSTRAINT FK_34BFA3ECE26B496B FOREIGN KEY (decided_by_id) REFERENCES teacher (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE TABLE document_revision_check (id UUID NOT NULL, limited BOOLEAN NOT NULL, confirmed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, revision_id UUID NOT NULL, profile_id UUID DEFAULT NULL, list_item_id UUID DEFAULT NULL, checked_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uq_document_revision_check_revision ON document_revision_check (revision_id)');
        $this->addSql('CREATE INDEX IDX_6B4D7320CCFA12B8 ON document_revision_check (profile_id)');
        $this->addSql('CREATE INDEX IDX_6B4D7320CE208F53 ON document_revision_check (list_item_id)');
        $this->addSql('CREATE INDEX IDX_6B4D73202199DB86 ON document_revision_check (checked_by_id)');
        $this->addSql('ALTER TABLE document_revision_check ADD CONSTRAINT FK_6B4D73201DFA7C8F FOREIGN KEY (revision_id) REFERENCES document_revision (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE document_revision_check ADD CONSTRAINT FK_6B4D7320CCFA12B8 FOREIGN KEY (profile_id) REFERENCES specific_profile (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE document_revision_check ADD CONSTRAINT FK_6B4D7320CE208F53 FOREIGN KEY (list_item_id) REFERENCES list_item (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE document_revision_check ADD CONSTRAINT FK_6B4D73202199DB86 FOREIGN KEY (checked_by_id) REFERENCES teacher (id) NOT DEFERRABLE');

        // Only who approves: the reviews before that have no place in the old model.
        $this->addSql('INSERT INTO folder_review_profile (id, folder_id, specific_profile_id, list_item_id) SELECT a.id, a.folder_id, a.specific_profile_id, a.list_item_id FROM folder_approver a INNER JOIN folder_approval_step s ON s.id = a.step_id WHERE NOT EXISTS (SELECT 1 FROM folder_approval_step n WHERE n.folder_id = s.folder_id AND n.position > s.position)');

        // The steps of a model always have a name; without one it is the step of the folder, which decides by its people.
        $this->addSql("INSERT INTO form_approval_step (id, position, name, state, decided_at, note, revision_id, profile_id, decided_by_id, element_scoped) SELECT s.id, s.position, s.name, s.state, s.decided_at, s.note, fr.id, (SELECT p.specific_profile_id FROM approval_step_profile p WHERE p.step_id = s.id ORDER BY p.id LIMIT 1), s.decided_by_id, s.element_scoped FROM approval_step s INNER JOIN form_submission_revision fr ON fr.revision_id = s.revision_id WHERE s.name <> ''");
        $this->addSql("INSERT INTO document_revision_check (id, limited, confirmed_at, revision_id, profile_id, list_item_id, checked_by_id) SELECT s.id, CASE WHEN EXISTS (SELECT 1 FROM approval_step_profile p WHERE p.step_id = s.id AND p.limited = TRUE) THEN TRUE ELSE FALSE END, CASE WHEN s.state = 'approved' THEN s.decided_at ELSE NULL END, s.revision_id, (SELECT p.specific_profile_id FROM approval_step_profile p WHERE p.step_id = s.id ORDER BY p.id LIMIT 1), (SELECT p.list_item_id FROM approval_step_profile p WHERE p.step_id = s.id ORDER BY p.id LIMIT 1), s.decided_by_id FROM approval_step s WHERE s.added = TRUE");

        $this->addSql('DROP TABLE approval_step_profile');
        $this->addSql('DROP TABLE approval_step');
        $this->addSql('DROP TABLE folder_approver');
        $this->addSql('DROP TABLE folder_approval_step');
    }
}
