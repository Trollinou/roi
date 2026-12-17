/**
 * Contrats TypeScript partagés pour l'API hors-ligne EEA (roi-types).
 * Rigoureusement isolé de tout runtime DOM ou WordPress.
 */

import type { ContenuResponse } from './contenu';
import type { PgnString } from '../chess';

export type OfflineDeviceMode = 'club' | 'individual';
export type OfflineDeviceStatus = 'active' | 'revoked' | 'expired';

export interface DeviceActivateRequest {
	device_name: string;
	requested_mode?: OfflineDeviceMode;
}

export interface DeviceActivateResponse {
	device_uuid: string;
	device_token: string;
	mode: OfflineDeviceMode;
	allowed_member_ids: number[];
}

export interface DevicePairRequest {
	pairing_code: string;
	device_name: string;
}

export interface DevicePairResponse {
	device_uuid: string;
	device_token: string;
	mode: OfflineDeviceMode;
}

export interface DeviceManifestResponse {
	device_status: OfflineDeviceStatus;
	allow_final_flush: boolean;
	mode: OfflineDeviceMode;
	current_season: string;
	min_required_app_version: string;
	server_catalog_version: string;
	server_time_utc: string;
	delta: {
		full_reset_required: boolean;
		changed_course_ids: number[];
		changed_content_ids: number[];
		deleted_content_ids: number[];
		media_urls_count: number;
		estimated_payload_kb: number;
	};
}

export type ProfileAvatarPiece = 'pawn' | 'knight' | 'bishop' | 'rook' | 'queen' | 'king';
export type ProfileAvatarPieceColor = 'white' | 'black';
export type ProfileAvatarPieceSet =
	| 'cburnett'
	| 'merida'
	| 'alpha'
	| 'cardinal'
	| 'dubrovny'
	| 'fantasy'
	| 'firi'
	| 'maestro'
	| 'tatiana'
	| 'staunty';
export type ProfileAvatarBgColor =
	| 'blue'
	| 'emerald'
	| 'amber'
	| 'rose'
	| 'violet'
	| 'cyan'
	| 'orange'
	| 'indigo'
	| 'teal'
	| 'pink';

export interface ProfileAvatar {
	piece: ProfileAvatarPiece;
	piece_color: ProfileAvatarPieceColor;
	piece_set: ProfileAvatarPieceSet;
	bg_color: ProfileAvatarBgColor;
	updated_at: string; // ISO-8601 UTC
}

export interface OfflineMinimizedProfile {
	member_id: number;
	nom: string;
	prenom: string;
	display_name: string;
	groups: Array< { id: number; name: string; slug: string } >;
	assigned_course_ids: number[];
	elements_valides: number[];
	reset_watermark_at: string | null;
	avatar?: ProfileAvatar | null;
}

export interface OfflineAvatarPushItem {
	member_id: number;
	avatar: ProfileAvatar;
}

export interface OfflineAvatarPushRequest {
	avatars: OfflineAvatarPushItem[];
}

export type OfflineAvatarPushStatus = 'accepted' | 'ignored_older' | 'forbidden';

export interface OfflineAvatarBatchResponse {
	results: Array< {
		member_id: number;
		status: OfflineAvatarPushStatus;
	} >;
}

export interface ProfileAvatarsMapResponse {
	avatars: Record< string, ProfileAvatar | null >;
}

export interface OfflineDeviceProfilesResponse {
	profiles: OfflineMinimizedProfile[];
}

export interface OfflineProgressPushItem {
	client_event_uuid: string;
	member_id: number;
	element_id: number;
	time_spent?: number;
	attempts?: number;
	source?: 'club' | 'offline';
	validated_at_client: string; // ISO-8601 UTC
}

export interface OfflineProgressBatchResponse {
	results: Array< {
		client_event_uuid: string;
		status: 'accepted' | 'duplicate_ignored' | 'stale_after_reset' | 'forbidden';
	} >;
}

export interface OfflineGamePushItem {
	client_uuid: string;
	member_id: number;
	difficulty_level: number;
	hints_count: number;
	takebacks_count: number;
	duration: number;
	pgn: PgnString;
	played_at_client: string; // ISO-8601 UTC
}

export interface OfflineGamesBatchResponse {
	results: Array< {
		client_uuid: string;
		status: 'accepted' | 'duplicate_ignored' | 'forbidden';
		id?: number;
	} >;
}

export interface ContenuBatchResponse {
	items: Array< ContenuResponse & { media_urls?: string[] } >;
	missing_ids: number[];
}

export interface CatalogForceResetResponse {
	success: boolean;
	catalog_version: string;
	catalog_epoch: number;
	updated_at: string;
}

export interface OfflineDeviceListItem {
	id: number;
	device_uuid: string;
	mode: OfflineDeviceMode;
	device_name: string;
	activated_by_user_id: number;
	activation_email: string;
	status: OfflineDeviceStatus;
	allow_final_flush: boolean;
	last_catalog_version: string | null;
	last_sync_at: string | null;
	revoked_at: string | null;
	created_at: string;
}

export interface OfflineDevicesListResponse {
	devices: OfflineDeviceListItem[];
	total: number;
	total_pages: number;
	page: number;
	per_page: number;
}

export interface PairingCodeCreateResponse {
	code: string;
	expires_at: string;
}
