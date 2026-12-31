<?php

namespace App\Core;

use PDOException;
use Throwable;

class ErrorHandler
{
    public static function handle(Throwable $e): void
    {
        [$code, $message] = self::describe($e);

        if ($code === ResponseCode::HTTP_INTERNAL_SERVER_ERROR) {
            error_log((string) $e);
        }
        http_response_code($code);
        echo json_encode(['message' => $message]);
    }

    /** Code HTTP et message à montrer */
    public static function describe(Throwable $e): array
    {
        if ($e instanceof HttpException) {
            return [$e->getCode(), $e->getMessage()];
        }

        // Codes d'erreur MySQL / MariaDB
        $sqlCode = $e instanceof PDOException ? ($e->errorInfo[1] ?? null) : null;
        switch ($sqlCode) {
            case 1062:
                return [ResponseCode::HTTP_CONFLICT, "Cette valeur existe déjà"];
            case 1451:
                return [ResponseCode::HTTP_CONFLICT, "Suppression impossible : cet élément est utilisé ailleurs"];
            case 1452:
                return [ResponseCode::HTTP_UNPROCESSABLE_ENTITY, "Un élément lié est introuvable"];
            case 1205:
            case 1213:
                return [ResponseCode::HTTP_CONFLICT, "Une autre opération est en cours sur ces données, veuillez réessayer"];
            case 1048:
            case 1264:
            case 1265:
            case 1292:
            case 1366:
            case 1406:
            case 4025:
                return [ResponseCode::HTTP_UNPROCESSABLE_ENTITY, "Une des valeurs envoyées est invalide ou trop longue"];
        }
        return [ResponseCode::HTTP_INTERNAL_SERVER_ERROR, "Erreur interne du serveur"];
    }
}
