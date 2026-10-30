<?php
/**
 * Bootstrap for the editor blocks.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait Caidel_Blocks_Trait {

	/**
	 * Load the block classes and register their hooks.
	 */
	public function init_blocks() {
		// The finder answers from the same builders the agent API uses, so a
		// shopper and an agent are shown the same catalogue by the same code.
		if ( ! $this->agent_assistant instanceof Caidel_Agent_Assistant || ! $this->agent_rest instanceof Caidel_Agent_Rest ) {
			return;
		}

		require_once __DIR__ . '/blocks/class-caidel-advice-block.php';
		require_once __DIR__ . '/blocks/class-caidel-chat.php';

		$block = new Caidel_Advice_Block( $this->agent_assistant, $this->agent_rest );
		$block->register();

		// Site-wide rather than placed: a shopper's question arrives on whatever
		// page they happen to be reading, which is the whole point of it.
		$chat = new Caidel_Chat( $this->get_settings(), $this->agent_assistant );
		$chat->register();
	}
}
