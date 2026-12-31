<?php

namespace App\Core;

use Exception;

/** Erreur destinée au client : le message est renvoyé tel quel avec le code HTTP */
class HttpException extends Exception
{
}
