<?php

namespace App\Exceptions;

/** Googleの許可が切れたか取り消されたので、つなぎ直しが要る */
class GoogleReconnectException extends \RuntimeException {}
