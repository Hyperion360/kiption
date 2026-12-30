<?php
return new class extends Kip\Migrations\Migration {
    public function up(Kip\Database $db): void
    {
        // Where the emailed link leads once used (an App\SignupDestination key).
        $db->query('ALTER TABLE email_verifications ADD COLUMN destination TEXT');
        $db->query('ALTER TABLE login_links ADD COLUMN destination TEXT');
    }

    public function down(Kip\Database $db): void
    {
        $db->query('ALTER TABLE email_verifications DROP COLUMN destination');
        $db->query('ALTER TABLE login_links DROP COLUMN destination');
    }
};
