<x-filament-panels::page>
    <x-filament::section heading="Portable business database">
        <div class="space-y-4">
            <p>Export all database records and settings for {{ $this->record->name }}. The SQL contains business tables without a tenant ID column and can be imported into another live or test workspace using the same application schema.</p>
            <p>Import replaces the destination’s data, users, permissions and settings. Its business name, workspace address and live/test relationship stay the same. The previous database is saved first in Database Backups, including when a replacement fails. Download that SQL and import it here to restore a previous version.</p>
            <p>Files contain confidential business data, password hashes and MFA secrets. Uploaded images and documents are stored separately and are not bundled. Managed file references use portable paths and are assigned to the destination’s own storage directory on import. Copy the original uploaded files into that directory separately so images and documents are available.</p>
            <p>Database IDs are assigned afresh on import; public identifiers are renewed when they conflict with another workspace. Existing sessions are signed out. Device tokens are invalidated, and passkeys already used by another workspace must be registered again. Passwords and authenticator MFA are transferred.</p>
        </div>
    </x-filament::section>
</x-filament-panels::page>
