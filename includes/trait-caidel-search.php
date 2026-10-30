<?php
/**
 * Bootstrap for the CAIDEL retrieval-backed product search.
 *
 * @package Caidel
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait Caidel_Search_Trait {

	/**
	 * Catalogue payload builder, shared with the blocks.
	 *
	 * @var Caidel_Agent_Rest|null
	 */
	private $agent_rest = null;

	/**
	 * Assistant payload builder, shared with the blocks.
	 *
	 * @var Caidel_Agent_Assistant|null
	 */
	private $agent_assistant = null;

	/**
	 * Load the search classes and register their hooks.
	 */
	public function init_search() {
		$directory = __DIR__ . '/search/';

		// Endpoints first: the REST class resolves its constants from it at load time.
		require_once $directory . 'class-caidel-agent-endpoints.php';
		require_once $directory . 'class-caidel-search.php';
		require_once $directory . 'class-caidel-search-client.php';
		require_once $directory . 'class-caidel-search-query.php';
		require_once $directory . 'class-caidel-search-filters.php';
		require_once $directory . 'class-caidel-agent-formatter.php';
		require_once $directory . 'class-caidel-agent-criteria.php';
		require_once $directory . 'class-caidel-assistant-client.php';
		require_once $directory . 'class-caidel-agent-assistant.php';
		require_once $directory . 'class-caidel-agent-rest.php';
		require_once $directory . 'class-caidel-agent-openapi.php';
		require_once $directory . 'class-caidel-agent-mcp.php';
		require_once $directory . 'class-caidel-agent-discovery.php';

		$client = new Caidel_Search_Client( $this->get_settings() );

		/*
		 * The agent endpoint is registered whether or not retrieval is configured.
		 * It falls back to keyword search on its own, so agents have one stable
		 * address that does not appear and disappear with a setting.
		 */
		$formatter = new Caidel_Agent_Formatter();

		$rest = new Caidel_Agent_Rest( $client, $formatter );
		$rest->register();

		$this->agent_rest = $rest;

		// The assistant endpoints proxy the CAIDEL service, which needs the site host
		// and the deployment origin that only this plugin knows. They also reload
		// every recommended product from WooCommerce, so a stale indexed price never
		// reaches an agent.
		$assistant = new Caidel_Agent_Assistant( new Caidel_Assistant_Client( $client ), $formatter, $rest );
		$assistant->register();

		$this->agent_assistant = $assistant;

		$openapi = new Caidel_Agent_Openapi( $assistant );
		$openapi->register();

		// The MCP server answers from the REST payload builders rather than from its
		// own query code, so a tool result and a JSON response cannot disagree.
		$mcp = new Caidel_Agent_Mcp( $rest, $assistant );
		$mcp->register();

		// Advertising is the part the merchant can switch off. The endpoints above
		// are not, so an agent that already holds the address never finds it gone.
		$discovery = new Caidel_Agent_Discovery( $this->get_settings(), $assistant );
		$discovery->register();

		if ( ! $client->is_enabled() ) {
			return;
		}

		$query = new Caidel_Search_Query( $client );
		$query->register();

		$filters = new Caidel_Search_Filters();
		$filters->register();
	}
}
