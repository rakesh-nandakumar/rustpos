<?php

namespace App\Filament\Actions;

use App\Services\DeviceSessions;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\View\View;

class DeviceSessionsAction
{
    public static function make(string $guard = 'web'): Action
    {
        return Action::make('sessions')
            ->label('Sessions')
            ->icon(Heroicon::OutlinedComputerDesktop)
            ->modalHeading(fn (Authenticatable $record): string => 'Sessions: '.$record->name)
            ->modalContent(function (Authenticatable $record, Action $action) use ($guard): View {
                abort_unless($action->isAuthorized(), 403);

                return view('filament.users.device-sessions', [
                    'sessions' => app(DeviceSessions::class)->forUser($record, $guard),
                    'available' => config('session.driver') === 'database',
                ]);
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }
}
