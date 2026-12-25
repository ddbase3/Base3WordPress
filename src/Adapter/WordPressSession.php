<?php declare(strict_types=1);

namespace Base3\Base3WordPress\Adapter;

use Base3\CoreFoundation\Session\AbstractSession;
use RuntimeException;

/** PHP session storage scoped to WordPress's validated login identity. */
final class WordPressSession extends AbstractSession {

	private const NAMESPACE_KEY = '_base3';
	private const AUTH_CONTEXT_KEY = '_base3_auth_context';

	private bool $hasResumed = false;

	/** @inheritDoc */
	public function getId(): string {
		// A released identity is useful without opening a session or taking a lock.
		if (session_status() === PHP_SESSION_ACTIVE && ($this->started() || parent::getId() === '')) {
			$this->start();
		}
		return parent::getId();
	}

	/** @inheritDoc */
	public function start(): bool {
		if ($this->started()) return $this->bindActiveSession();
		if (parent::getId() !== '') {
			// The shared lifecycle validates the original PHP session ID and
			// freshly loaded login binding. Never bind/rotate on a resume.
			if (!$this->startNativeSession()) return false;
			$this->hasResumed = true;
			return true;
		}
		if (session_status() === PHP_SESSION_DISABLED) throw new RuntimeException('PHP session support is disabled.');
		if (session_status() !== PHP_SESSION_ACTIVE && headers_sent()) {
			throw new RuntimeException('Cannot start BASE3 session after response headers.');
		}
		if (!$this->startNativeSession(function(): void {
			session_set_cookie_params([
				'httponly' => true,
				'secure' => is_ssl(),
				'samesite' => 'Lax',
				'path' => defined('COOKIEPATH') ? COOKIEPATH : '/'
			]);
		})) return false;
		return $this->bindActiveSession();
	}

	private function bindActiveSession(): bool {
		try {
			$this->bindIdentity();
			return true;
		} catch (\Throwable $error) {
			// Failed binding must not save unvalidated session data.
			session_abort();
			$this->isStarted = false;
			throw $error;
		}
	}

	/** @inheritDoc */
	protected function resumeIdentityBinding(): mixed {
		try {
			$identity = $this->currentIdentity();
			if (($_SESSION[self::AUTH_CONTEXT_KEY] ?? null) !== $identity) return new \stdClass();

			// On resume the host's current user may have been cached before a
			// long wait. Revalidate the existing WP login token through its
			// own manager, not through an independent authentication system.
			if (!$this->started()) {
				$userId = get_current_user_id();
				if ($userId > 0) {
					wp_cache_delete($userId, 'user_meta');
					if (!\WP_Session_Tokens::get_instance($userId)->verify(wp_get_session_token())) {
						return new \stdClass();
					}
				}
			}
			return $identity;
		} catch (\Throwable) {
			// Every invalid binding is distinct so two failed checks never match.
			return new \stdClass();
		}
	}

	public function get(string $key, mixed $default = null): mixed {
		return $this->access(fn() => $_SESSION[self::NAMESPACE_KEY][$key] ?? $default);
	}

	public function set(string $key, mixed $value): void {
		$this->access(function() use ($key, $value): void {
			if (!is_array($_SESSION[self::NAMESPACE_KEY] ?? null)) {
				$_SESSION[self::NAMESPACE_KEY] = [];
			}
			$_SESSION[self::NAMESPACE_KEY][$key] = $value;
		});
	}

	public function has(string $key): bool {
		return $this->access(fn() => is_array($_SESSION[self::NAMESPACE_KEY] ?? null)
			&& array_key_exists($key, $_SESSION[self::NAMESPACE_KEY]));
	}

	public function remove(string $key): void {
		$this->access(function() use ($key): void {
			unset($_SESSION[self::NAMESPACE_KEY][$key]);
		});
	}

	/** Preserve the lazy initial access; a post-release access is only a short scope. */
	private function access(callable $work): mixed {
		if (!$this->started() && parent::getId() !== '') return $this->withSession($work);
		if (!$this->start()) throw new RuntimeException('Existing BASE3 session could not be opened.');
		return $work();
	}

	private function currentIdentity(): string {
		$userId = get_current_user_id();
		if ($userId <= 0) return 'anonymous';
		$token = wp_get_session_token();
		if ($token === '') throw new RuntimeException('WordPress login session token is unavailable.');
		return 'wordpress:' . $userId . ':' . hash_hmac('sha256', $token, wp_salt('auth'));
	}

	private function bindIdentity(): void {
		$identity = $this->currentIdentity();
		$previous = $_SESSION[self::AUTH_CONTEXT_KEY] ?? null;
		if ($previous === $identity) return;
		if ($this->hasResumed) throw new RuntimeException('WordPress identity changed after the session was released.');

		// A PHPSESSID alone must never carry BASE3 state into a different WP login.
		unset($_SESSION[self::NAMESPACE_KEY]);
		if ($previous !== null || $identity !== 'anonymous') {
			if (headers_sent() || !session_regenerate_id(true)) {
				throw new RuntimeException('Cannot rotate BASE3 session after WordPress identity changed.');
			}
		}
		$_SESSION[self::AUTH_CONTEXT_KEY] = $identity;
	}
}
