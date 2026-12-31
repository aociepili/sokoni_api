<?php

namespace App\Core;

/**
 * Contexte d'une opération déjà faite hors connexion, pendant son enregistrement par Sync.
 * L'échange a eu lieu : les règles qui la refuseraient en ligne deviennent des écarts à vérifier.
 */
class Offline
{
    private static ?self $current = null;

    /** @var array<string, array> écarts constatés : type, message, local, server */
    public array $warnings = [];

    /**
     * @param string $date  date réelle de l'opération, à l'heure de la base
     * @param array  $rates taux de change utilisés par l'appareil, par id de devise
     */
    public function __construct(public readonly string $deviceId, public readonly string $date, public readonly array $rates = [])
    {
    }

    public static function current(): ?self
    {
        return self::$current;
    }

    public function run(callable $action)
    {
        self::$current = $this;
        try {
            return $action();
        } finally {
            self::$current = null;
        }
    }

    public function warn(string $type, string $message, array $local, array $server): void
    {
        $this->warnings["$type $message"] = ['type' => $type, 'message' => $message, 'local' => $local, 'server' => $server];
    }
}
