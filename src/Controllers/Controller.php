<?php

namespace App\Controllers;

use App\Core\HttpException;
use App\Core\ResponseCode;
use App\Middlewares\Connexion;

class Controller
{
    /** Exige un utilisateur connecté, avec toutes les permissions données */
    protected function acces(string ...$permissions): array
    {
        return (new Connexion())->verifAcces(...$permissions);
    }

    /** Corps JSON de la requête */
    protected function body(): array
    {
        $json = file_get_contents("php://input");
        if (trim($json) === '') {
            return [];
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new HttpException("Le corps de la requête n'est pas un JSON valide", ResponseCode::HTTP_BAD_REQUEST);
        }
        return $data;
    }

    /** Paramètres de l'URL et corps JSON réunis */
    protected function params(): array
    {
        return array_merge($_GET, $this->body());
    }

    protected function json(array $data, int $code = ResponseCode::HTTP_OK): void
    {
        http_response_code($code);
        echo json_encode($data);
    }

    protected function liste(array $rows): void
    {
        $this->json(['size' => count($rows), 'data' => $rows]);
    }

    protected function cree(string $message, int $id): void
    {
        $this->json(['message' => $message, 'id' => $id], ResponseCode::HTTP_CREATED);
    }

    /** Normalise un numéro au format 243XXXXXXXXX, ou null s'il est invalide */
    public function formatPhoneNumber($phone)
    {
        // Supprimer tout caractère non numérique
        $phone = preg_replace('/\D/', '', $phone);

        // Retirer l'indicatif 243 ou le 0 initial
        $phone = preg_replace('/^(243|0)/', '', $phone);

        return strlen($phone) === 9 ? "243" . $phone : null;
    }
}
