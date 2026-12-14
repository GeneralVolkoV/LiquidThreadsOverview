<?php

use MediaWiki\Html\Html;
use MediaWiki\Linker\Linker;
use MediaWiki\MainConfigNames;
use MediaWiki\MediaWikiServices;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IReadableDatabase;

class FlowOverview extends SpecialPage {

	private const TOPIC_TITLE_CHANGE_TYPES = [ 'new-post', 'edit-title' ];
	private const AUTHOR_CHANGE_TYPES = [ 'new-post', 'reply' ];
	private const HIDDEN_STATES = [ 'hide', 'delete', 'suppress' ];

	/** Filter flags: URL/subpage name => message key */
	private const FLAGS = [
		'hideclosed' => 'flowoverview-hideclosed',
		'hidesummarized' => 'flowoverview-hidesummarized',
		'hidedeleted' => 'flowoverview-hidedeleted',
	];

	/** Which topics to show (logged-in users only): URL value => message key */
	private const SCOPES = [
		'all' => 'flowoverview-scope-all',
		'participated' => 'flowoverview-scope-participated',
		'created' => 'flowoverview-scope-created',
	];

	/** Older subpage/URL names, still accepted */
	private const SCOPE_ALIASES = [ 'mine' => 'participated' ];

	private const DEFAULT_LIMIT = 100;
	private const MAX_LIMIT = 1000;

	public function __construct() {
		// Since MW 1.47 only the name may be passed to the constructor.
		parent::__construct( 'FlowOverview' );
	}

	public function getRestriction(): string {
		return 'edit';
	}

	public function isIncludable(): bool {
		return true;
	}

	protected function getGroupName(): string {
		return 'wiki';
	}

	/**
	 * The output depends on the viewer (permission, time zone, own topics),
	 * so pages that transclude this special page must not keep it in the
	 * parser cache.
	 */
	public function maxIncludeCacheTime(): int {
		return 0;
	}

	/* ---------- Options ---------- */

	/**
	 * Options come from the subpage (limit/offset/flags, e.g. "50/0/hideclosed,participated")
	 * and, when the page is called directly, from the URL (form and paging links).
	 */
	private function getOptions( ?string $par ): array {
		$opts = [ 'limit' => self::DEFAULT_LIMIT, 'offset' => 0, 'scope' => 'all' ];
		foreach ( self::FLAGS as $flag => $msg ) {
			$opts[$flag] = false;
		}

		$parts = explode( '/', trim( $par ?? '' ) );
		if ( isset( $parts[0] ) && trim( $parts[0] ) !== '' ) {
			$opts['limit'] = intval( $parts[0] );
		}
		if ( isset( $parts[1] ) && trim( $parts[1] ) !== '' ) {
			$opts['offset'] = intval( $parts[1] );
		}
		if ( isset( $parts[2] ) ) {
			foreach ( explode( ',', $parts[2] ) as $flag ) {
				$flag = strtolower( trim( $flag ) );
				$flag = self::SCOPE_ALIASES[$flag] ?? $flag;
				if ( isset( self::FLAGS[$flag] ) ) {
					$opts[$flag] = true;
				} elseif ( isset( self::SCOPES[$flag] ) ) {
					$opts['scope'] = $flag;
				}
			}
		}

		// When transcluded, the request belongs to the article, not to us.
		if ( !$this->including() ) {
			$request = $this->getRequest();
			$opts['limit'] = $request->getInt( 'limit', $opts['limit'] );
			$opts['offset'] = $request->getInt( 'offset', $opts['offset'] );
			// Unchecked checkboxes are not submitted, so the marker "filter"
			// tells us that the flags in the URL are complete.
			if ( $request->getCheck( 'filter' ) ) {
				foreach ( self::FLAGS as $flag => $msg ) {
					$opts[$flag] = $request->getBool( $flag );
				}
				$scope = $request->getVal( 'scope', 'all' );
				$scope = self::SCOPE_ALIASES[$scope] ?? $scope;
				$opts['scope'] = isset( self::SCOPES[$scope] ) ? $scope : 'all';
			}
		}

		$opts['limit'] = max( 1, min( $opts['limit'], self::MAX_LIMIT ) );
		$opts['offset'] = max( 0, $opts['offset'] );
		if ( !$this->getUser()->isRegistered() ) {
			$opts['scope'] = 'all';
		}
		return $opts;
	}

	private function getQuery( array $opts, int $offset ): array {
		$query = [ 'limit' => $opts['limit'], 'offset' => $offset, 'filter' => 1 ];
		foreach ( self::FLAGS as $flag => $msg ) {
			if ( $opts[$flag] ) {
				$query[$flag] = 1;
			}
		}
		if ( $opts['scope'] !== 'all' ) {
			$query['scope'] = $opts['scope'];
		}
		return $query;
	}

	/* ---------- Database ---------- */

	/**
	 * Topics with their current status, filtered and paged in the database.
	 * Fetches one row more than the limit to know whether there is a next page.
	 */
	private function getRecentTopics( IReadableDatabase $dbr, array $opts, int $myId ): array {
		// Latest revision of the root post: holds the moderation state of the topic
		// ('', 'lock', 'hide', 'delete', 'suppress').
		$latestPost = $dbr->newSelectQueryBuilder()
			->select( 'MAX(lp.rev_id)' )
			->from( 'flow_revision', 'lp' )
			->where( [ 'lp.rev_type_id = wf.workflow_id', 'lp.rev_type' => 'post' ] )
			->caller( __METHOD__ )
			->getSQL();
		// Latest revision of the topic summary.
		$latestSummary = $dbr->newSelectQueryBuilder()
			->select( 'MAX(ls.rev_id)' )
			->from( 'flow_revision', 'ls' )
			->where( [ 'ls.rev_type_id = wf.workflow_id', 'ls.rev_type' => 'post-summary' ] )
			->caller( __METHOD__ )
			->getSQL();

		$qb = $dbr->newSelectQueryBuilder()
			->select( [
				'namespace' => 'wf.workflow_namespace',
				'title' => 'wf.workflow_title_text',
				'timestamp' => 'wf.workflow_last_update_timestamp',
				'workflowid' => 'wf.workflow_id',
				'post_state' => 'rp.rev_mod_state',
				'summary_rev' => 'rs.rev_id',
				'summary_state' => 'rs.rev_mod_state',
			] )
			->from( 'flow_workflow', 'wf' )
			->join( 'flow_topic_list', 'tl', 'tl.topic_id = wf.workflow_id' )
			->leftJoin( 'flow_revision', 'rp', [
				'rp.rev_type_id = wf.workflow_id',
				"rp.rev_id = ($latestPost)",
			] )
			->leftJoin( 'flow_revision', 'rs', [
				'rs.rev_type_id = wf.workflow_id',
				"rs.rev_id = ($latestSummary)",
			] );

		if ( $opts['hideclosed'] ) {
			$qb->where( "(rp.rev_mod_state IS NULL OR rp.rev_mod_state <> 'lock')" );
		}
		if ( $opts['hidedeleted'] ) {
			$qb->where( "(rp.rev_mod_state IS NULL OR rp.rev_mod_state NOT IN ('delete','suppress'))" );
		}
		if ( $opts['hidesummarized'] ) {
			$qb->where( "(rs.rev_id IS NULL OR rs.rev_mod_state IN ('hide','delete','suppress'))" );
		}
		if ( $opts['scope'] === 'participated' && $myId > 0 ) {
			$mine = $dbr->newSelectQueryBuilder()
				->select( '1' )
				->from( 'flow_tree_node', 'mt' )
				->join( 'flow_revision', 'mr', 'mr.rev_type_id = mt.tree_descendant_id' )
				->where( [
					'mt.tree_ancestor_id = wf.workflow_id',
					'mr.rev_type' => 'post',
					'mr.rev_change_type' => self::AUTHOR_CHANGE_TYPES,
					'mr.rev_user_id' => $myId,
				] )
				->caller( __METHOD__ )
				->getSQL();
			$qb->where( "EXISTS ($mine)" );
		}
		if ( $opts['scope'] === 'created' && $myId > 0 ) {
			// The topic was opened by the viewer: author of the root post.
			$created = $dbr->newSelectQueryBuilder()
				->select( '1' )
				->from( 'flow_revision', 'cr' )
				->where( [
					'cr.rev_type_id = wf.workflow_id',
					'cr.rev_type' => 'post',
					'cr.rev_change_type' => 'new-post',
					'cr.rev_user_id' => $myId,
				] )
				->caller( __METHOD__ )
				->getSQL();
			$qb->where( "EXISTS ($created)" );
		}

		return iterator_to_array(
			$qb->orderBy( [ 'wf.workflow_last_update_timestamp', 'wf.workflow_id' ], 'DESC' )
				->limit( $opts['limit'] + 1 )
				->offset( $opts['offset'] )
				->caller( __METHOD__ )
				->fetchResultSet(),
			false
		);
	}

	private function decodeContent( $row ): string {
		$content = (string)$row->rev_content;
		$flags = explode( ',', (string)$row->rev_flags );
		if ( in_array( 'gzip', $flags, true ) ) {
			$inflated = @gzinflate( $content );
			if ( $inflated !== false ) {
				$content = $inflated;
			}
		}
		return mb_scrub( $content, 'UTF-8' );
	}

	/**
	 * Current title of each topic (latest "new-post"/"edit-title" revision).
	 *
	 * @param IReadableDatabase $dbr
	 * @param string[] $workflowIds
	 * @return string[] [ workflowId => title ]
	 */
	private function getTopicNames( IReadableDatabase $dbr, array $workflowIds ): array {
		if ( !$workflowIds ) {
			return [];
		}
		$res = $dbr->newSelectQueryBuilder()
			->select( [ 'rev_type_id', 'rev_content', 'rev_flags' ] )
			->from( 'flow_revision' )
			->where( [
				'rev_type_id' => $workflowIds,
				'rev_type' => 'post',
				'rev_change_type' => self::TOPIC_TITLE_CHANGE_TYPES,
			] )
			->orderBy( 'rev_id', 'ASC' )
			->caller( __METHOD__ )
			->fetchResultSet();
		$names = [];
		foreach ( $res as $row ) {
			// Later revisions overwrite earlier ones.
			$names[$row->rev_type_id] = mb_substr( $this->decodeContent( $row ), 0, 100 );
		}
		return $names;
	}

	/**
	 * Creator and participants of all given topics, fetched in one query.
	 *
	 * Participants are shown only for posts that are not deleted or suppressed,
	 * so the overview reveals nothing Flow itself would hide. For marking the
	 * viewer's own topics all posts count (same rule as the "participated" filter).
	 *
	 * @param IReadableDatabase $dbr
	 * @param string[] $workflowIds
	 * @return array [ workflowId => [ 'creator' => ?array, 'participants' => array[], 'authorIds' => int[] ] ]
	 */
	private function getParticipants( IReadableDatabase $dbr, array $workflowIds ): array {
		if ( !$workflowIds ) {
			return [];
		}
		$res = $dbr->newSelectQueryBuilder()
			->select( [
				'topic' => 'tree_ancestor_id',
				'post' => 'rev_type_id',
				'rev_change_type',
				'rev_user_id',
				'rev_user_ip',
				'rev_mod_state',
			] )
			->from( 'flow_tree_node', 'tn' )
			->join( 'flow_revision', 'rv', 'rev_type_id=tree_descendant_id' )
			->where( [ 'tree_ancestor_id' => $workflowIds, 'rev_type' => 'post' ] )
			->orderBy( 'rev_id', 'ASC' )
			->caller( __METHOD__ )
			->fetchResultSet();

		// Per post: author (from the revision that created it) and latest moderation state.
		$posts = [];
		foreach ( $res as $row ) {
			$topic = $row->topic;
			$post = $row->post;
			if ( !isset( $posts[$topic][$post] ) ) {
				$posts[$topic][$post] = [ 'author' => null, 'state' => '' ];
			}
			if ( $posts[$topic][$post]['author'] === null
				&& in_array( $row->rev_change_type, self::AUTHOR_CHANGE_TYPES, true )
			) {
				$posts[$topic][$post]['author'] = [
					'id' => (int)$row->rev_user_id,
					'ip' => (string)$row->rev_user_ip,
				];
			}
			$posts[$topic][$post]['state'] = (string)$row->rev_mod_state;
		}

		$result = [];
		foreach ( $posts as $topic => $topicPosts ) {
			$creator = null;
			$participants = [];
			$authorIds = [];
			foreach ( $topicPosts as $post => $info ) {
				if ( $info['author'] === null ) {
					continue;
				}
				if ( $info['author']['id'] > 0 ) {
					$authorIds[$info['author']['id']] = true;
				}
				if ( in_array( $info['state'], [ 'delete', 'suppress' ], true ) ) {
					continue;
				}
				// The root post of a topic has the same id as the topic itself.
				if ( (string)$post === (string)$topic ) {
					$creator = $info['author'];
				}
				$key = $info['author']['id'] > 0 ? 'u' . $info['author']['id'] : 'ip' . $info['author']['ip'];
				$participants[$key] = $info['author'];
			}
			$result[$topic] = [
				'creator' => $creator,
				'participants' => array_values( $participants ),
				'authorIds' => array_keys( $authorIds ),
			];
		}
		return $result;
	}

	/**
	 * User names for the given ids. Users hidden by a block are left out
	 * unless the viewer may see them.
	 *
	 * @param int[] $ids
	 * @return string[] [ id => name ]
	 */
	private function getUserNames( array $ids ): array {
		$ids = array_values( array_unique( array_filter( $ids ) ) );
		if ( !$ids ) {
			return [];
		}
		$query = MediaWikiServices::getInstance()->getUserIdentityLookup()
			->newSelectQueryBuilder()
			->whereUserIds( $ids )
			->caller( __METHOD__ );
		if ( !$this->getAuthority()->isAllowed( 'hideuser' ) ) {
			$query->hidden( false );
		}
		$names = [];
		foreach ( $query->fetchUserIdentities() as $identity ) {
			$names[$identity->getId()] = $identity->getName();
		}
		return $names;
	}

	/* ---------- Output ---------- */

	private function getStatus( $row ): array {
		$state = (string)( $row->post_state ?? '' );
		return [
			'closed' => $state === 'lock',
			'summarized' => $row->summary_rev !== null
				&& !in_array( (string)$row->summary_state, self::HIDDEN_STATES, true ),
			'deleted' => $state === 'delete' || $state === 'suppress',
		];
	}

	private function getStatusText( array $status ): string {
		$text = '';
		if ( $status['closed'] ) {
			$text .= $this->msg( 'flowoverview-c' )->text();
		}
		if ( $status['summarized'] ) {
			$text .= $this->msg( 'flowoverview-s' )->text();
		}
		if ( $status['deleted'] ) {
			$text .= $this->msg( 'flowoverview-d' )->text();
		}
		return $text;
	}

	/**
	 * Link to a user page (or contributions of an IP), or null if the user
	 * must not be shown.
	 */
	private function personLink( array $person, array $names ): ?string {
		if ( $person['id'] > 0 ) {
			if ( !isset( $names[$person['id']] ) ) {
				return null;
			}
			return Linker::userLink( $person['id'], $names[$person['id']] );
		}
		if ( $person['ip'] === '' ) {
			return null;
		}
		return Linker::userLink( 0, $person['ip'] );
	}

	private function filterForm( array $opts ): string {
		$html = Html::openElement( 'form', [
				'method' => 'get',
				'action' => $this->getConfig()->get( MainConfigNames::Script ),
				'class' => 'flowoverview-filter',
			] ) .
			Html::hidden( 'title', $this->getPageTitle()->getPrefixedDBkey() ) .
			Html::hidden( 'filter', '1' ) .
			Html::hidden( 'limit', (string)$opts['limit'] );
		if ( $this->getUser()->isRegistered() ) {
			$html .= Html::rawElement( 'label', [ 'for' => 'flowoverview-scope' ],
					$this->msg( 'flowoverview-scope' )->escaped() ) . ' ' .
				Html::openElement( 'select', [
					'name' => 'scope',
					'id' => 'flowoverview-scope',
					'class' => 'flowoverviewtoggler',
				] );
			foreach ( self::SCOPES as $scope => $msg ) {
				$html .= Html::element( 'option', [
					'value' => $scope,
					'selected' => $opts['scope'] === $scope,
				], $this->msg( $msg )->text() );
			}
			$html .= Html::closeElement( 'select' ) . ' ';
		}
		foreach ( self::FLAGS as $flag => $msg ) {
			$id = 'flowoverview-' . $flag;
			$html .= Html::check( $flag, $opts[$flag],
					[ 'id' => $id, 'value' => '1', 'class' => 'flowoverviewtoggler' ] ) .
				Html::label( $this->msg( $msg )->text(), $id ) . ' ';
		}
		return $html .
			Html::submitButton( $this->msg( 'flowoverview-apply' )->text() ) .
			Html::closeElement( 'form' );
	}

	private function pagingLinks( array $opts, bool $hasMore ): string {
		$linkRenderer = $this->getLinkRenderer();
		$links = [];
		if ( $opts['offset'] > 0 ) {
			$links[] = $linkRenderer->makeKnownLink( $this->getPageTitle(),
				$this->msg( 'flowoverview-prev' )->numParams( $opts['limit'] )->text(), [],
				$this->getQuery( $opts, max( 0, $opts['offset'] - $opts['limit'] ) ) );
		}
		if ( $hasMore ) {
			$links[] = $linkRenderer->makeKnownLink( $this->getPageTitle(),
				$this->msg( 'flowoverview-next' )->numParams( $opts['limit'] )->text(), [],
				$this->getQuery( $opts, $opts['offset'] + $opts['limit'] ) );
		}
		return $links ? Html::rawElement( 'p', [ 'class' => 'flowoverview-paging' ],
			implode( $this->msg( 'pipe-separator' )->escaped(), $links ) ) : '';
	}

	private function tableHeader(): string {
		return Html::openElement( 'table', [ 'class' => 'sortable flowoverview', 'style' => 'width:100%' ] ) .
			Html::openElement( 'tr' ) .
			Html::element( 'th', [ 'style' => 'width:18%;text-align:left' ], $this->msg( 'flowoverview-article' )->text() ) .
			Html::element( 'th', [ 'style' => 'width:32%;text-align:left' ], $this->msg( 'flowoverview-topic' )->text() ) .
			Html::element( 'th', [ 'style' => 'width:12%;text-align:left' ], $this->msg( 'flowoverview-creator' )->text() ) .
			Html::element( 'th', [ 'style' => 'width:20%;text-align:left' ], $this->msg( 'flowoverview-participants' )->text() ) .
			Html::element( 'th', [ 'style' => 'width:5%;text-align:left' ], $this->msg( 'flowoverview-status' )->text() ) .
			Html::element( 'th', [ 'style' => 'width:13%' ], $this->msg( 'flowoverview-time' )->text() ) .
			Html::closeElement( 'tr' );
	}

	private function tableRow( array $row ): string {
		$classes = [ 'flowoverviewrow' ];
		if ( $row['status']['closed'] ) {
			$classes[] = 'flowoverviewc';
		}
		if ( $row['status']['summarized'] ) {
			$classes[] = 'flowoverviews';
		}
		if ( $row['status']['deleted'] ) {
			$classes[] = 'flowoverviewd';
		}
		if ( $row['mine'] ) {
			$classes[] = 'flowoverviewmine';
		}
		return Html::openElement( 'tr', [ 'class' => implode( ' ', $classes ) ] ) .
			Html::rawElement( 'td', [], Html::element( 'a', [ 'href' => $row['titleurl'] ], $row['titledisplay'] ) ) .
			Html::element( 'td', [], $row['name'] ) .
			Html::rawElement( 'td', [ 'data-sort-value' => $row['creatorsort'] ], $row['creator'] ?? '' ) .
			Html::rawElement( 'td', [ 'data-sort-value' => count( $row['participants'] ) ],
				implode( $this->msg( 'comma-separator' )->escaped(), $row['participants'] ) ) .
			Html::element( 'td', [], $this->getStatusText( $row['status'] ) ) .
			Html::element( 'td', [ 'data-sort-value' => $row['timesort'], 'style' => 'text-align:center' ], $row['timedisplay'] ) .
			Html::closeElement( 'tr' );
	}

	public function execute( $par ) {
		if ( !$this->including() ) {
			$this->setHeaders();
			// Shows the usual "permission denied" page to non-editors.
			$this->checkPermissions();
		} elseif ( !$this->userCanExecute( $this->getUser() ) ) {
			// Transcluded into an article: show nothing to readers without the right.
			return;
		}

		$user = $this->getUser();
		$myId = $user->isRegistered() ? $user->getId() : 0;
		$opts = $this->getOptions( $par );

		$dbr = MediaWikiServices::getInstance()->getConnectionProvider()->getReplicaDatabase();
		$topics = $this->getRecentTopics( $dbr, $opts, $myId );
		$hasMore = count( $topics ) > $opts['limit'];
		$topics = array_slice( $topics, 0, $opts['limit'] );

		$workflowIds = array_map( static fn ( $r ) => $r->workflowid, $topics );
		$topicNames = $this->getTopicNames( $dbr, $workflowIds );
		$participants = $this->getParticipants( $dbr, $workflowIds );
		$userIds = [];
		foreach ( $participants as $info ) {
			foreach ( $info['participants'] as $person ) {
				$userIds[] = $person['id'];
			}
		}
		$names = $this->getUserNames( $userIds );

		$out = $this->getOutput();
		$out->addModuleStyles( 'ext.FlowOverview.styles' );

		if ( !$this->including() ) {
			$out->addModules( 'ext.FlowOverview' );
			$out->addHTML( $this->filterForm( $opts ) );
		}

		if ( !$topics ) {
			$out->addHTML( Html::element( 'p', [], $this->msg( 'flowoverview-none' )->text() ) );
		} else {
			$out->addHTML( Html::element( 'p', [],
				$this->msg( 'flowoverview-explanation' )
					->numParams( $opts['offset'] + 1, $opts['offset'] + count( $topics ) )->text() ) );

			$lang = $this->getLanguage();
			$html = $this->tableHeader();
			foreach ( $topics as $row ) {
				$title = Title::makeTitleSafe( (int)$row->namespace, $row->title );
				if ( !$title ) {
					continue;
				}
				$info = $participants[$row->workflowid]
					?? [ 'creator' => null, 'participants' => [], 'authorIds' => [] ];

				$creatorLink = $info['creator'] ? $this->personLink( $info['creator'], $names ) : null;
				$creatorSort = '';
				if ( $creatorLink !== null ) {
					$creatorSort = $info['creator']['id'] > 0
						? $names[$info['creator']['id']]
						: $info['creator']['ip'];
				}
				$links = [];
				foreach ( $info['participants'] as $person ) {
					$link = $this->personLink( $person, $names );
					if ( $link !== null ) {
						$links[] = $link;
					}
				}

				$html .= $this->tableRow( [
					'titleurl' => $title->getFullURL(),
					'titledisplay' => $title->getText(),
					'name' => $topicNames[$row->workflowid] ?? 'unknown',
					'creator' => $creatorLink,
					'creatorsort' => $creatorSort,
					'participants' => $links,
					'mine' => $myId > 0 && in_array( $myId, $info['authorIds'], true ),
					'status' => $this->getStatus( $row ),
					'timesort' => $row->timestamp,
					'timedisplay' => $lang->userTimeAndDate( $row->timestamp, $user ),
				] );
			}
			$out->addHTML( $html . Html::closeElement( 'table' ) );
		}

		if ( $this->including() ) {
			// No form and no paging inside articles; link to the full overview instead.
			$out->addHTML( Html::rawElement( 'p', [ 'class' => 'flowoverview-more' ],
				$this->getLinkRenderer()->makeKnownLink( $this->getPageTitle(),
					$this->msg( 'flowoverview-more' )->text(), [],
					$this->getQuery( $opts, 0 ) ) ) );
		} else {
			$out->addHTML( $this->pagingLinks( $opts, $hasMore ) );
		}
	}
}
