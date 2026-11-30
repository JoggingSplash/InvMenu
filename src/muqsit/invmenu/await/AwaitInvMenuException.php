<?php

declare(strict_types=1);

namespace muqsit\invmenu\await;

use RuntimeException;
use Throwable;

final class AwaitInvMenuException extends RuntimeException{

	public const REASON_SEND_FAILED = 0;
	public const REASON_MENU_CLOSED = 1;
	public const REASON_PLAYER_DISCONNECTED = 2;
	public const REASON_NOT_VIEWING = 3;

	public function __construct(
		string $message,
		int $reason,
		?Throwable $previous = null
	){
		parent::__construct($message, $reason, $previous);
	}

	public function getReason() : int{
		return $this->code;
	}
}
