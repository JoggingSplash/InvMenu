<?php

declare(strict_types=1);

namespace muqsit\invmenu\await;

use Closure;
use Generator;
use muqsit\invmenu\InvMenu;
use muqsit\invmenu\InvMenuHandler;
use muqsit\invmenu\session\PlayerManager;
use muqsit\invmenu\transaction\DeterministicInvMenuTransaction;
use pocketmine\player\Player;
use SOFe\AwaitGenerator\Await;
use WeakReference;

final class InvMenuAwaiter{

	private int $next_waiter_id = 0;

	/** @var WeakReference<InvMenu> */
	readonly private WeakReference $menu;

	/** @var array<int, array<int, Closure() : void>> */
	private array $close_waiters = [];

	/** @var array<int, array<int, array{Closure(DeterministicInvMenuTransaction) : void, Closure(AwaitInvMenuException) : void}>> */
	private array $transaction_waiters = [];

	readonly private PlayerManager $player_manager;

	public function __construct(InvMenu $menu){
		$this->menu = WeakReference::create($menu);
		$this->player_manager = InvMenuHandler::getPlayerManager();
	}

	public function destroy() : void{
		$this->close_waiters = [];
		$this->transaction_waiters = [];
	}

	/**
	 * @return Generator<mixed, Await::RESOLVE|null|Await::RESOLVE_MULTI|Await::REJECT|Await::ONCE|Await::ALL|Await::RACE|Generator, mixed, void>
	 */
	public function await(Player $player, ?string $name = null) : Generator{
		$menu = $this->menu->get();
		if($menu === null){
			throw new AwaitInvMenuException("Menu has been destroyed", AwaitInvMenuException::REASON_SEND_FAILED);
		}
		if(!$player->isConnected() || $this->player_manager->getNullable($player) === null){
			throw new AwaitInvMenuException("Player {$player->getName()} is not connected", AwaitInvMenuException::REASON_PLAYER_DISCONNECTED);
		}

		yield from Await::promise(static function(Closure $resolve, Closure $reject) use($menu, $player, $name) : void{
			$menu->send($player, $name, static function(bool $success) use($player, $resolve, $reject) : void{
				if($success){
					$resolve();
				}elseif(!$player->isConnected()){
					$reject(new AwaitInvMenuException("Player {$player->getName()} disconnected while opening menu", AwaitInvMenuException::REASON_PLAYER_DISCONNECTED));
				}else{
					$reject(new AwaitInvMenuException("Failed to send menu to {$player->getName()}", AwaitInvMenuException::REASON_SEND_FAILED));
				}
			});
		});
	}

	/**
	 * @return Generator<mixed, Await::RESOLVE|null|Await::RESOLVE_MULTI|Await::REJECT|Await::ONCE|Await::ALL|Await::RACE|Generator, mixed, void>
	 */
	public function awaitClose(Player $player) : Generator{
		$menu = $this->menu->get();
		$session = $this->player_manager->getNullable($player);
		if(!$player->isConnected() || $session === null){
			throw new AwaitInvMenuException("Player {$player->getName()} is not connected", AwaitInvMenuException::REASON_PLAYER_DISCONNECTED);
		}
		if($menu === null || $session->current?->menu !== $menu){
			throw new AwaitInvMenuException("Player {$player->getName()} is not viewing this menu", AwaitInvMenuException::REASON_NOT_VIEWING);
		}

		$player_id = $player->getId();
		$waiter_id = $this->next_waiter_id++;
		try{
			yield from Await::promise(function(Closure $resolve) use($player_id, $waiter_id) : void{
				$this->close_waiters[$player_id][$waiter_id] = $resolve;
			});
		}finally{
			unset($this->close_waiters[$player_id][$waiter_id]);
			if(empty($this->close_waiters[$player_id])){
				unset($this->close_waiters[$player_id]);
			}
		}
	}

	/**
	 * @return Generator<mixed, Await::RESOLVE|null|Await::RESOLVE_MULTI|Await::REJECT|Await::ONCE|Await::ALL|Await::RACE|Generator, mixed, DeterministicInvMenuTransaction>
	 */
	public function awaitTransaction(Player $player, ?string $name = null) : Generator{
		$session = $this->player_manager->getNullable($player);
		if(!$player->isConnected() || $session === null){
			throw new AwaitInvMenuException("Player {$player->getName()} is not connected", AwaitInvMenuException::REASON_PLAYER_DISCONNECTED);
		}

		$menu = $this->menu->get();
		if($menu === null){
			throw new AwaitInvMenuException("Menu has been destroyed", AwaitInvMenuException::REASON_SEND_FAILED);
		}
		if($session->current?->menu !== $menu){
			yield from $this->await($player, $name);
		}

		$player_id = $player->getId();
		$waiter_id = $this->next_waiter_id++;
		try{
			return yield from Await::promise(function(Closure $resolve, Closure $reject) use($player_id, $waiter_id) : void{
				$this->transaction_waiters[$player_id][$waiter_id] = [$resolve, $reject];
			});
		}finally{
			unset($this->transaction_waiters[$player_id][$waiter_id]);
			if(empty($this->transaction_waiters[$player_id])){
				unset($this->transaction_waiters[$player_id]);
			}
		}
	}

	public function hasTransactionWaiters(Player $player) : bool{
		return isset($this->transaction_waiters[$player->getId()]);
	}

	public function resolveTransaction(Player $player, DeterministicInvMenuTransaction $transaction) : void{
		$player_id = $player->getId();

		if(isset($this->transaction_waiters[$player_id])){
			$waiters = $this->transaction_waiters[$player_id];
			unset($this->transaction_waiters[$player_id]);

			foreach($waiters as [$resolve, $_]){
				$resolve($transaction);
			}
		}
	}

	public function onClose(Player $player) : void{
		$player_id = $player->getId();

		$close_waiters = $this->close_waiters[$player_id] ?? [];
		unset($this->close_waiters[$player_id]);
		foreach($close_waiters as $resolve){
			$resolve();
		}

		$transaction_waiters = $this->transaction_waiters[$player_id] ?? [];
		unset($this->transaction_waiters[$player_id]);
		if($transaction_waiters !== []){
			$exception = $player->isConnected()
				? new AwaitInvMenuException("Player {$player->getName()} closed the menu", AwaitInvMenuException::REASON_MENU_CLOSED)
				: new AwaitInvMenuException("Player {$player->getName()} disconnected", AwaitInvMenuException::REASON_PLAYER_DISCONNECTED);
			foreach($transaction_waiters as [$_, $reject]){
				$reject($exception);
			}
		}
	}
}
