<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * Messenger: Lesestatus und Reaktionen auf Nachrichten (B-109), je durch die Schule abschaltbar.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('messenger.read_receipts', true);
        $this->migrator->add('messenger.allow_reactions', true);
    }

    public function down(): void
    {
        $this->migrator->delete('messenger.read_receipts');
        $this->migrator->delete('messenger.allow_reactions');
    }
};
