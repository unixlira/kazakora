<?php

namespace App\Services\Bunny;

use RuntimeException;

/** BUNNY_STORAGE_PASSWORD vazio no .env. */
class BunnyNaoConfigurado extends RuntimeException {}
