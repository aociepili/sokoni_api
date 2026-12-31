<?php

namespace App\Core;

/** Photos envoyées par les utilisateurs, rangées dans public/img/. Le nom est aléatoire : il change à chaque envoi */
class Image
{
    public const MAX_SIZE = 2 * 1024 * 1024;

    private const MAX_SIDE = 4000;
    private const EXTENSIONS = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];

    /**
     * @param array  $file   élément de $_FILES, vide si rien n'a été envoyé
     * @param string $folder sous-dossier de public/img, ex : products/1
     * @return string chemin depuis la racine du projet, à enregistrer en base
     */
    public static function save(array $file, string $folder): string
    {
        if (!isset($file['error']) || is_array($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
            self::invalid("Le fichier image est obligatoire");
        }
        if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $file['size'] > self::MAX_SIZE) {
            self::invalid("La photo est trop lourde : 2 Mo au maximum");
        }
        if ($file['error'] !== UPLOAD_ERR_OK) {
            self::invalid("La photo n'a pas été reçue en entier, veuillez réessayer");
        }

        // Le type est lu dans le contenu, jamais dans le nom envoyé
        $info = @getimagesize($file['tmp_name']);
        $extension = self::EXTENSIONS[$info[2] ?? 0] ?? self::invalid("La photo doit être au format JPEG, PNG ou WebP");
        if ($info[0] < 1 || $info[1] < 1 || max($info[0], $info[1]) > self::MAX_SIDE) {
            self::invalid("La photo ne doit pas dépasser " . self::MAX_SIDE . " pixels de côté");
        }

        $path = "public/img/$folder/" . bin2hex(random_bytes(16)) . ".$extension";
        $target = self::root() . $path;
        if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0755, true) && !is_dir(dirname($target))) {
            throw new \RuntimeException("Dossier impossible à créer : " . dirname($target));
        }
        if (!move_uploaded_file($file['tmp_name'], $target)) {
            throw new \RuntimeException("Photo impossible à enregistrer : $target");
        }
        return $path;
    }

    /** Supprime une photo créée par save() ; tout autre chemin est ignoré */
    public static function delete(?string $path): void
    {
        if ($path !== null && preg_match('#^public/img/[a-z]+/\d+/[0-9a-f]{32}\.(jpg|png|webp)$#', $path) && is_file(self::root() . $path)) {
            unlink(self::root() . $path);
        }
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2) . '/';
    }

    private static function invalid(string $message): never
    {
        throw new HttpException($message, ResponseCode::HTTP_UNPROCESSABLE_ENTITY);
    }
}
