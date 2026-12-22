<?php

namespace App\Notifications\WhatsApp;

use Illuminate\Support\Facades\Log;

class NullWhatsAppGateway implements WhatsAppGateway
{
    public function send(string $toPhone, string $message): bool
    {
        Log::info('whatsapp.skipped', ['to' => $toPhone, 'reason' => 'whatsapp_disabled']);

        return false;
    }
}
