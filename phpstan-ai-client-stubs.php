<?php
/**
 * Stubs for the WordPress AI client (WordPress 7.0+), which the WordPress
 * stubs in use do not cover yet.
 *
 * @package revisions-digest
 */

/**
 * @return bool
 */
function wp_supports_ai(): bool {}

/**
 * @param mixed $prompt
 * @return WP_AI_Client_Prompt_Builder
 */
function wp_ai_client_prompt( $prompt = null ): WP_AI_Client_Prompt_Builder {}

class WP_AI_Client_Prompt_Builder {
	public function using_system_instruction( string $instruction ): self {}
	public function using_max_tokens( int $max_tokens ): self {}
	public function is_supported_for_text_generation(): bool {}
	/**
	 * @return string|WP_Error
	 */
	public function generate_text() {}
}
