<?php

namespace App\Services\Agenda;

use RuntimeException;

/** Only user-safe messages; never attach provider bodies or token exceptions. */
final class MicrosoftAgendaException extends RuntimeException {}
