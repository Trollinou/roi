<?php
/**
 * Device Context DTO for offline EEA authentication.
 *
 * @package ROI
 */

declare(strict_types=1);

namespace ROI\DTO;

/**
 * Immutable context representing an authenticated offline device.
 */
readonly class Device_Context_DTO {

	/**
	 * Constructor.
	 *
	 * @param string $device_uuid          Unique device UUID v4.
	 * @param string $mode                 Device mode ('club' or 'individual').
	 * @param string $status               Device status ('active', 'revoked', or 'expired').
	 * @param bool   $allow_final_flush    Whether one final write flush is permitted.
	 * @param int    $activated_by_user_id WordPress user ID that activated or generated pairing for the device.
	 * @param string $activation_email     Reference email for individual devices.
	 * @param string $token_hash           SHA-256 hash of the device token (never exposed in REST responses).
	 */
	public function __construct(
		public string $device_uuid,
		public string $mode,
		public string $status,
		public bool $allow_final_flush,
		public int $activated_by_user_id,
		public string $activation_email,
		public string $token_hash = '',
	) {}

	/**
	 * Checks whether this device operates in club mode.
	 *
	 * @return bool
	 */
	public function is_club(): bool {
		return 'club' === $this->mode;
	}

	/**
	 * Checks whether this device operates in individual mode.
	 *
	 * @return bool
	 */
	public function is_individual(): bool {
		return 'individual' === $this->mode;
	}

	/**
	 * Checks whether this device is currently active.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return 'active' === $this->status;
	}
}
