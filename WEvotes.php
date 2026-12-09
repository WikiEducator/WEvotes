<?php
# ex: tabstop=8 shiftwidth=8 noexpandtab
/**
 * @package MediaWiki
 * @subpackage WEvotes
 * @author Jim Tittsler <jimt@oer.me>
 * @licence GPL-2.0-or-later
 */

if ( !defined( 'MEDIAWIKI' ) ) {
	die( "This file is an extension to the MediaWiki software and cannot be used standalone.\n" );
}

use MediaWiki\MediaWikiServices;

class WEvotesHooks {
	/**
	 * Register WEvotes database schema updates.
	 *
	 * @param DatabaseUpdater|null $updater
	 * @return bool
	 */
	public static function onLoadExtensionSchemaUpdates( $updater = null ) {
		if ( $updater === null ) {
			return true;
		}
		$dbType = $updater->getDB()->getType();
		if ( $dbType === 'mysql' || $dbType === 'sqlite' ) {
			$sql = dirname( __FILE__ ) . '/wevotes.sql';
			$updater->addExtensionTable( 'wevotes', $sql );
		}
		return true;
	}

	public static function onParserAfterTidy( &$parser, &$text ) {
		if ( strpos( $text, 'wevote' ) === false ) {
			return true;
		}
		$parser->getOutput()->addModules( [ 'ext.WEvotes' ] );
		return true;
	}
}

class APIWEvotes extends ApiBase {
	/** Width of the wev_pid and wev_vid columns */
	const MAX_ID_LENGTH = 64;

	public function __construct( $mainModule, $moduleName ) {
		parent :: __construct( $mainModule, $moduleName, 'vo' );
	}

	public function execute() {
		$user = $this->getUser();
		$params = $this->extractRequestParams();
		$mode = isset( $params['mode'] ) ? $params['mode'] : 'vote';

		if ( !isset( $params['pid'] ) ) {
			$this->dieWithError( new RawMessage( 'pid argument not supplied' ), 'missingpid' );
		}
		$pid = preg_replace( '/[^-_.a-z0-9]/i', '', $params['pid'] );
		if ( ( $pid <> $params['pid'] ) || ( strlen( $pid ) == 0 )
			|| ( strlen( $pid ) > self::MAX_ID_LENGTH ) ) {
			$this->dieWithError( new RawMessage( 'invalid pid argument' ), 'invalidpid' );
		}

		if ( $mode === 'get' ) {
			$dbr = MediaWikiServices::getInstance()->getConnectionProvider()->getReplicaDatabase();

			// Fetch totals grouped by vid
			$res = $dbr->select(
				'wevotes',
				array( 'wev_vid', 'SUM(wev_vote) AS vote_sum' ),
				array( 'wev_pid' => $pid ),
				__METHOD__,
				array( 'GROUP BY' => 'wev_vid' )
			);
			$totals = array();
			foreach ( $res as $row ) {
				$totals[$row->wev_vid] = intval( $row->vote_sum );
			}

			// Fetch current user's votes
			$myVotes = array();
			if ( $user->isRegistered() ) {
				$resMy = $dbr->select(
					'wevotes',
					array( 'wev_vid', 'wev_vote' ),
					array(
						'wev_pid' => $pid,
						'wev_user_name' => $user->getName(),
					),
					__METHOD__
				);
				foreach ( $resMy as $row ) {
					$myVotes[$row->wev_vid] = intval( $row->wev_vote );
				}
			}

			$result = $this->getResult();
			$data = array(
				'totals' => $totals,
				'myvotes' => $myVotes,
			);
			$result->addValue( null, $this->getModuleName(), $data );
			return;
		}

		// Otherwise: mode === 'vote' (write vote)
		if ( !$user->isRegistered() ) {
			$this->dieWithError( new RawMessage( 'must be logged in to vote' ), 'notloggedin' );
		}

		if ( !isset( $params['vid'] ) ) {
			$this->dieWithError( new RawMessage( 'vid argument not supplied' ), 'missingvid' );
		}
		$vid = preg_replace( '/[^-_.a-z0-9]/i', '', $params['vid'] );
		if ( ( $vid <> $params['vid'] ) || ( strlen( $vid ) == 0 )
			|| ( strlen( $vid ) > self::MAX_ID_LENGTH ) ) {
			$this->dieWithError( new RawMessage( 'invalid vid argument' ), 'invalidvid' );
		}

		if ( !isset( $params['vote'] ) ) {
			$this->dieWithError( new RawMessage( 'vote argument not supplied' ), 'missingvote' );
		}
		if ( !in_array( intval( $params['vote'] ), array( -1, 0, 1 ) ) ) {
			$this->dieWithError( new RawMessage( 'bad vote value' ), 'badvote' );
		}

		if ( !isset( $params['page'] ) ) {
			$this->dieWithError( new RawMessage( 'page argument not supplied' ), 'missingpage' );
		}

		// gmdate(), not date(): the value is labelled UTC ('Z')
		$tstamp = gmdate( 'Y-m-d\TH:i:s.000\Z' );

		$dbw = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		$userName = $user->getName();

		// Insert, or replace this user's earlier vote on the item, in one
		// statement: a separate select-then-insert lets two near-
		// simultaneous requests both insert and collide on the primary key.
		$dbw->upsert(
			'wevotes',
			array(
				'wev_pid' => $pid,
				'wev_vid' => $vid,
				'wev_user_name' => $userName,
				'wev_vote' => intval( $params['vote'] ),
				'wev_page' => intval( $params['page'] ),
				'wev_timestamp' => $tstamp,
			),
			array( array( 'wev_pid', 'wev_vid', 'wev_user_name' ) ),
			array(
				'wev_vote' => intval( $params['vote'] ),
				'wev_timestamp' => $tstamp,
				'wev_page' => intval( $params['page'] ),
			),
			__METHOD__
		);

		$result = $this->getResult();
		$result->addValue( 'vote', $this->getModuleName(), true );
	}

	/**
	 * The mode from the request, read directly so it is available to
	 * needsToken() and isWriteMode(), which run before execute().
	 */
	private function getMode() {
		return $this->getRequest()->getVal( $this->encodeParamName( 'mode' ), 'vote' );
	}

	/**
	 * Keep the token parameter unprefixed ('token', not 'votoken'): that
	 * is what mw.Api's postWithEditToken() sends.
	 */
	public function encodeParamName( $paramName ) {
		if ( $paramName === 'token' ) {
			return $paramName;
		}
		return parent::encodeParamName( $paramName );
	}

	/**
	 * Casting a vote needs a CSRF token (and, as a consequence, POST),
	 * so another site cannot vote on behalf of a logged-in user.
	 */
	public function needsToken() {
		return $this->getMode() === 'get' ? false : 'csrf';
	}

	/**
	 * Voting writes to the database: declaring it makes the API refuse
	 * votes while the wiki is read-only. Fetching totals stays allowed.
	 */
	public function isWriteMode() {
		return $this->getMode() !== 'get';
	}

	public function getAllowedParams() {
		return array (
			'pid' => null,
			'vid' => null,
			'vote' => null,
			'page' => null,
			'mode' => array(
				ApiBase::PARAM_TYPE => array( 'vote', 'get' ),
				ApiBase::PARAM_DFLT => 'vote',
			),
		);
	}

	public function getParamDescription() {
		return array (
			'pid' => 'voting group id',
			'vid' => 'vote item id',
			'vote' => 'vote value for this item',
			'page' => 'page the voting group appears on',
			'mode' => 'operation mode: vote (cast a vote) or get (fetch totals and user votes)',
		);
	}

	public function getDescription() {
		return 'record a vote or retrieve voting state';
	}

	protected function getExamples() {
		return array (
			'api.php?action=wevotes&vopid=1&vovid=0&vovote=-1&vopage=150999',
			'api.php?action=wevotes&vopid=1&vomode=get',
		);
	}

}
