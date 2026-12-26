<?php
/**
 * JauntyM Messenger
 * @copyright (c) 2026 JauntyM
 * @license GNU General Public License, version 2 (GPL-2.0)
 */

namespace jauntym\messenger\controller;

use phpbb\config\config;
use phpbb\db\driver\driver_interface;
use phpbb\request\request_interface;
use phpbb\user;
use phpbb\language\language;
use phpbb\auth\auth;
use Symfony\Component\HttpFoundation\JsonResponse;

class ajax_controller
{
	/** @var config */
	protected $config;
	/** @var driver_interface */
	protected $db;
	/** @var request_interface */
	protected $request;
	/** @var user */
	protected $user;
	/** @var language */
	protected $language;
	/** @var auth */
	protected $auth;

	protected $conv_table;
	protected $cu_table;
	protected $msg_table;
	protected $block_table;
	protected $uid;
	protected $root_path;
	protected $php_ext;

	const PAGE_SIZE   = 30;
	const TYPING_WINDOW = 8;
	const LIST_STEP = 60;
	const LIST_MAX = 600;
	const VERSION = '1.3.10';

	/**
	 * Actions that write to the database. Each one must arrive as a POST carrying a
	 * valid link hash, so it cannot be triggered by a cross-site request.
	 */
	protected static $write_actions = ['send', 'start', 'typing', 'read', 'delete_message', 'block', 'unblock', 'hide', 'unhide'];

	public function __construct(config $config, driver_interface $db, request_interface $request, user $user, language $language, auth $auth, $table_prefix, $root_path, $php_ext)
	{
		$this->config   = $config;
		$this->db       = $db;
		$this->request  = $request;
		$this->user     = $user;
		$this->language = $language;
		$this->auth     = $auth;
		$this->root_path = $root_path;
		$this->php_ext   = $php_ext;

		$this->conv_table  = $table_prefix . 'jauntym_conversations';
		$this->cu_table    = $table_prefix . 'jauntym_conv_users';
		$this->msg_table   = $table_prefix . 'jauntym_messages';
		$this->block_table = $table_prefix . 'jauntym_blocks';
		$this->uid         = (int) $this->user->data['user_id'];
	}

	/**
	 * Routed controllers don't auto-load every phpBB function file, so make sure
	 * the ones we rely on are available before handling a request.
	 */
	protected function ensure_functions()
	{
		if (!function_exists('utf8_clean_string'))
		{
			include($this->root_path . 'includes/utf/utf_tools.' . $this->php_ext);
		}
		if (!function_exists('generate_text_for_storage'))
		{
			include($this->root_path . 'includes/functions_content.' . $this->php_ext);
		}
		if (!function_exists('phpbb_get_user_avatar'))
		{
			include($this->root_path . 'includes/functions_display.' . $this->php_ext);
		}
	}

	public function handle()
	{
		$action = $this->request->variable('action', '');

		if ($action === 'version')
		{
			return new JsonResponse(['ok' => true, 'version' => self::VERSION]);
		}

		if ($this->uid === ANONYMOUS)
		{
			return $this->error('JAUNTYM_M_ERR_LOGIN', 403);
		}
		if (!$this->auth->acl_get('u_jauntym_messenger'))
		{
			return $this->error('JAUNTYM_M_ERR_NOPERM', 403);
		}

		// CSRF guard for every state-changing action: POST only, with a valid link
		// hash read from the POST data (never from the query string).
		if (in_array($action, self::$write_actions, true) && !$this->check_token())
		{
			return $this->error('JAUNTYM_M_ERR_TOKEN', 403);
		}

		$this->ensure_functions();

		try
		{
			switch ($action)
			{
				case 'conversations':  return $this->list_conversations();
				case 'messages':       return $this->get_messages();
				case 'send':           return $this->send_message();
				case 'start':          return $this->start_conversation();
				case 'search_users':   return $this->search_users();
				case 'typing':         return $this->set_typing();
				case 'read':           return $this->read_conversation();
				case 'delete_message': return $this->delete_message();
				case 'block':          return $this->block(true);
				case 'unblock':        return $this->block(false);
				case 'hide':           return $this->hide_conversation(true);
				case 'unhide':         return $this->hide_conversation(false);
				default:               return $this->error('JAUNTYM_M_ERR_GENERIC', 400);
			}
		}
		catch (\Throwable $e)
		{
			// Never expose the exception text (it can carry SQL or filesystem paths).
			return $this->error('JAUNTYM_M_ERR_GENERIC', 500);
		}
	}

	/**
	 * True only for a POST request carrying a valid 'jauntym_messenger' link hash.
	 */
	protected function check_token()
	{
		if (strtoupper($this->request->server('REQUEST_METHOD')) !== 'POST')
		{
			return false;
		}

		$hash = $this->request->variable('hash', '', false, request_interface::POST);

		return check_link_hash($hash, 'jauntym_messenger');
	}

	/* ----------------------------------------------------------------- *
	 *  Endpoints
	 * ----------------------------------------------------------------- */

	/**
	 * The conversation list is polled, so it is built from a fixed number of
	 * queries however many conversations the member has.
	 */
	protected function list_conversations()
	{
		// 'hidden' lists the conversations the member has hidden instead, so that they
		// can always be brought back. 'limit' grows when the member asks for more.
		$hidden = $this->request->variable('hidden', 0) ? 1 : 0;
		$limit  = min(self::LIST_MAX, max(self::LIST_STEP, $this->request->variable('limit', self::LIST_STEP)));

		$sql = 'SELECT c.conv_id, c.conv_last_time, c.conv_last_msg_id, cu.cu_unread
			FROM ' . $this->conv_table . ' c, ' . $this->cu_table . ' cu
			WHERE cu.user_id = ' . (int) $this->uid . '
				AND cu.cu_hidden = ' . (int) $hidden . '
				AND c.conv_id = cu.conv_id
			ORDER BY c.conv_last_time DESC, c.conv_id DESC';
		$result = $this->db->sql_query_limit($sql, $limit + 1);

		$rows = [];
		while ($row = $this->db->sql_fetchrow($result))
		{
			$rows[(int) $row['conv_id']] = $row;
		}
		$this->db->sql_freeresult($result);

		$has_more = (count($rows) > $limit);
		if ($has_more)
		{
			array_pop($rows);
		}

		$totals = $this->list_totals();

		if (empty($rows))
		{
			return new JsonResponse(['ok' => true, 'conversations' => [], 'has_more' => false] + $totals);
		}

		$sql = 'SELECT conv_id, user_id
			FROM ' . $this->cu_table . '
			WHERE ' . $this->db->sql_in_set('conv_id', array_keys($rows)) . '
				AND user_id <> ' . (int) $this->uid;
		$result = $this->db->sql_query($sql);

		$partner_of = [];
		while ($row = $this->db->sql_fetchrow($result))
		{
			$partner_of[(int) $row['conv_id']] = (int) $row['user_id'];
		}
		$this->db->sql_freeresult($result);

		$partner_ids = array_values(array_unique($partner_of));
		$users       = $this->load_users($partner_ids);
		$sessions    = $this->load_sessions($partner_ids);
		$blocked     = array_flip($this->all_block_ids());

		$last_ids = [];
		foreach ($rows as $row)
		{
			if ((int) $row['conv_last_msg_id'] > 0)
			{
				$last_ids[] = (int) $row['conv_last_msg_id'];
			}
		}
		$snippets = $this->load_snippets($last_ids);

		$out = [];
		foreach ($rows as $conv_id => $row)
		{
			$pid = isset($partner_of[$conv_id]) ? $partner_of[$conv_id] : 0;
			if (!$pid || !isset($users[$pid]))
			{
				continue;
			}

			$u        = $users[$pid];
			$presence = $this->presence($u, isset($sessions[$pid]) ? $sessions[$pid] : null, isset($blocked[$pid]));
			$last_id  = (int) $row['conv_last_msg_id'];
			$last     = isset($snippets[$last_id]) ? $snippets[$last_id] : ['text' => '', 'mine' => false];

			$out[] = [
				'conv_id'      => $conv_id,
				'user_id'      => $pid,
				'name'         => $this->plain_name($u['username']),
				'avatar'       => $this->avatar($u),
				'online'       => $presence['online'],
				'snippet'      => $last['text'],
				'snippet_mine' => $last['mine'],
				'time'         => $row['conv_last_time'] ? $this->user->format_date((int) $row['conv_last_time']) : '',
				'unread'       => (int) $row['cu_unread'],
			];
		}

		return new JsonResponse(['ok' => true, 'conversations' => $out, 'has_more' => $has_more] + $totals);
	}

	/**
	 * How many conversations the member has hidden, and how many unread messages the
	 * visible ones hold. Only conversations whose other member still exists count.
	 */
	protected function list_totals()
	{
		$totals = ['hidden_count' => 0, 'unread_total' => 0];

		$sql = 'SELECT me.cu_hidden, COUNT(me.conv_id) AS n, SUM(me.cu_unread) AS unread
			FROM ' . $this->cu_table . ' me, ' . $this->cu_table . ' other, ' . USERS_TABLE . ' u
			WHERE me.user_id = ' . (int) $this->uid . '
				AND other.conv_id = me.conv_id
				AND other.user_id <> me.user_id
				AND u.user_id = other.user_id
			GROUP BY me.cu_hidden';
		$result = $this->db->sql_query($sql);
		while ($row = $this->db->sql_fetchrow($result))
		{
			if ((int) $row['cu_hidden'])
			{
				$totals['hidden_count'] = (int) $row['n'];
			}
			else
			{
				$totals['unread_total'] = (int) $row['unread'];
			}
		}
		$this->db->sql_freeresult($result);

		return $totals;
	}

	/**
	 * Read-only: returns a page of messages. Marking the conversation read is a
	 * separate POST ('read'), which the client sends once it has shown the messages.
	 */
	protected function get_messages()
	{
		$conv_id = $this->request->variable('conv_id', 0);
		$before  = $this->request->variable('before', 0);
		$from    = $this->request->variable('from', 0);

		$member = $this->member_row($conv_id);
		if (!$member)
		{
			return $this->error('JAUNTYM_M_ERR_NOT_MEMBER', 403);
		}

		$where = 'conv_id = ' . (int) $conv_id;
		if ($before > 0)
		{
			$where .= ' AND msg_id < ' . (int) $before;
		}

		$sql = 'SELECT msg_id, author_id, msg_text, bbcode_uid, bbcode_bitfield, bbcode_options, msg_time, msg_deleted
			FROM ' . $this->msg_table . '
			WHERE ' . $where . '
			ORDER BY msg_id DESC';
		$result = $this->db->sql_query_limit($sql, self::PAGE_SIZE + 1);

		$rows = [];
		while ($row = $this->db->sql_fetchrow($result))
		{
			$rows[] = $row;
		}
		$this->db->sql_freeresult($result);

		$has_more = (count($rows) > self::PAGE_SIZE);
		if ($has_more)
		{
			array_pop($rows);
		}
		$rows = array_reverse($rows);

		$messages = [];
		foreach ($rows as $row)
		{
			$render = $this->render_text($row);
			$messages[] = [
				'msg_id'    => (int) $row['msg_id'],
				'author_id' => (int) $row['author_id'],
				'mine'      => ((int) $row['author_id'] === $this->uid),
				'html'      => $render['html'],
				'deleted'   => $render['deleted'],
				'time'      => $this->user->format_date((int) $row['msg_time']),
			];
		}

		// A page that has older messages on screen ('from' is the oldest one shown) is
		// also told which of those have been deleted since, as they are not in this answer.
		$deleted_ids = [];
		if (!$before && $from > 0 && !empty($rows) && $from < (int) $rows[0]['msg_id'])
		{
			$sql = 'SELECT msg_id FROM ' . $this->msg_table . '
				WHERE conv_id = ' . (int) $conv_id . '
					AND msg_id >= ' . (int) $from . '
					AND msg_id < ' . (int) $rows[0]['msg_id'] . '
					AND msg_deleted > 0';
			$result = $this->db->sql_query_limit($sql, 500);
			while ($row = $this->db->sql_fetchrow($result))
			{
				$deleted_ids[] = (int) $row['msg_id'];
			}
			$this->db->sql_freeresult($result);
		}
		$placeholder = $this->render_text(['msg_deleted' => 1]);

		$pid     = $this->partner_id($conv_id);
		$block   = $this->block_state($pid);
		$blocked = $block['i_blocked'] || $block['blocked_me'];
		$state   = $this->partner_state($conv_id, $blocked);

		return new JsonResponse([
			'ok'                => true,
			'conv_id'           => (int) $conv_id,
			'messages'          => $messages,
			'has_more'          => $has_more,
			'deleted_ids'       => $deleted_ids,
			'deleted_html'      => $placeholder['html'],
			'unread'            => (int) $member['cu_unread'],
			'partner'           => $this->build_partner($pid, $block),
			'partner_read_id'   => $state['read_id'],
			'partner_read_time' => $state['read_time'],
			'partner_typing'    => $state['typing'],
		]);
	}

	protected function send_message()
	{
		// CSRF token is verified for every write action in handle().
		if (!$this->can_dm())
		{
			return $this->error('JAUNTYM_M_ERR_DM', 403);
		}

		$text    = trim($this->request->variable('text', '', true));
		$conv_id = $this->request->variable('conv_id', 0);
		$to_user = $this->request->variable('to_user', 0);

		if ($text === '')
		{
			return $this->error('JAUNTYM_M_ERR_EMPTY', 400);
		}
		// The request service HTML-escapes input; count the characters the member typed,
		// as the textarea's maxlength does.
		if (utf8_strlen(html_entity_decode($text, ENT_COMPAT, 'UTF-8')) > (int) $this->config['jauntym_msgr_maxlen'])
		{
			return $this->error('JAUNTYM_M_ERR_TOOLONG', 400);
		}

		if ($conv_id === 0 && $to_user > 0)
		{
			if ($to_user === $this->uid)
			{
				return $this->error('JAUNTYM_M_ERR_SELF', 400);
			}

			$block = $this->block_state($to_user);
			if ($block['i_blocked'])
			{
				return $this->error('JAUNTYM_M_ERR_YOU_BLOCKED', 403);
			}
			if ($block['blocked_me'])
			{
				return $this->error('JAUNTYM_M_ERR_BLOCKED', 403);
			}

			$conv_id = $this->find_or_create_direct($to_user);
			if (!$conv_id)
			{
				return $this->error('JAUNTYM_M_ERR_RECIPIENT', 400);
			}
		}

		if (!$this->is_member($conv_id))
		{
			return $this->error('JAUNTYM_M_ERR_NOT_MEMBER', 403);
		}

		// Block check against the existing partner.
		$partner_id = $this->partner_id($conv_id);
		if ($partner_id)
		{
			$block = $this->block_state($partner_id);
			if ($block['i_blocked'])
			{
				return $this->error('JAUNTYM_M_ERR_YOU_BLOCKED', 403);
			}
			if ($block['blocked_me'])
			{
				return $this->error('JAUNTYM_M_ERR_BLOCKED', 403);
			}
		}

		$uid = $bitfield = '';
		$flags = 0;
		$warnings = [];
		$stored = $this->store_text($text, $uid, $bitfield, $flags, $warnings);

		// The parser refused something in the message (for example a font size above the
		// board's limit): tell the member instead of storing a message that differs from
		// what they wrote.
		if (!empty($warnings))
		{
			return new JsonResponse(['ok' => false, 'error' => $this->plain_warnings($warnings)], 400);
		}

		$now = time();

		// The message and the state that depends on it are written together: if any
		// write fails, phpBB rolls the transaction back and nothing is half-saved.
		$this->db->sql_transaction('begin');

		// First, in one statement, so that both members' rows are locked in the same
		// order by every sender: the other member gets one more unread message, and the
		// conversation is shown again for both. This also makes sends to one conversation
		// take turns, so its message ids follow the order in which messages become visible.
		//
		// Sending does not mark the conversation read for the sender: a message from the
		// other member may have arrived that their page has not shown yet. The page marks
		// it read once it is on screen.
		$sql = 'UPDATE ' . $this->cu_table . '
			SET cu_unread = CASE WHEN user_id <> ' . (int) $this->uid . ' THEN cu_unread + 1 ELSE cu_unread END,
				cu_typing_time = CASE WHEN user_id = ' . (int) $this->uid . ' THEN 0 ELSE cu_typing_time END,
				cu_hidden = 0
			WHERE conv_id = ' . (int) $conv_id;
		$this->db->sql_query($sql);

		$sql = 'INSERT INTO ' . $this->msg_table . ' ' . $this->db->sql_build_array('INSERT', [
			'conv_id'         => (int) $conv_id,
			'author_id'       => $this->uid,
			'msg_text'        => $stored,
			'bbcode_uid'      => $uid,
			'bbcode_bitfield' => $bitfield,
			'bbcode_options'  => (int) $flags,
			'msg_time'        => $now,
		]);
		$this->db->sql_query($sql);
		$msg_id = (int) $this->db->sql_nextid();

		// The pointer only ever moves forward to a newer message.
		$sql = 'UPDATE ' . $this->conv_table . '
			SET conv_last_msg_id = ' . (int) $msg_id . ', conv_last_time = ' . (int) $now . '
			WHERE conv_id = ' . (int) $conv_id . '
				AND conv_last_msg_id < ' . (int) $msg_id;
		$this->db->sql_query($sql);

		$this->db->sql_transaction('commit');

		return new JsonResponse([
			'ok'      => true,
			'conv_id' => (int) $conv_id,
			'message' => [
				'msg_id'    => $msg_id,
				'author_id' => $this->uid,
				'mine'      => true,
				'html'      => generate_text_for_display($stored, $uid, $bitfield, (int) $flags, true),
				'deleted'   => false,
				'time'      => $this->user->format_date($now),
			],
		]);
	}

	protected function start_conversation()
	{
		if (!$this->can_dm())
		{
			return $this->error('JAUNTYM_M_ERR_DM', 403);
		}

		$to_user = $this->request->variable('user_id', 0);
		if ($to_user === $this->uid)
		{
			return $this->error('JAUNTYM_M_ERR_SELF', 400);
		}

		$block = $this->block_state($to_user);
		if ($block['blocked_me'])
		{
			return $this->error('JAUNTYM_M_ERR_BLOCKED', 403);
		}

		if ($block['i_blocked'])
		{
			// The existing conversation with a member I have blocked can still be opened,
			// so its "Unblock user" entry stays reachable after the conversation was
			// hidden. Sending is refused in send_message(), and nothing new is created.
			$conv_id = ($to_user > 0) ? $this->find_direct($this->direct_key($this->uid, $to_user)) : 0;
			if (!$conv_id)
			{
				return $this->error('JAUNTYM_M_ERR_YOU_BLOCKED', 403);
			}
		}
		else
		{
			$conv_id = $this->find_or_create_direct($to_user);
			if (!$conv_id)
			{
				return $this->error('JAUNTYM_M_ERR_RECIPIENT', 400);
			}
		}

		$sql = 'UPDATE ' . $this->cu_table . '
			SET cu_hidden = 0
			WHERE conv_id = ' . (int) $conv_id . ' AND user_id = ' . (int) $this->uid;
		$this->db->sql_query($sql);

		return new JsonResponse(['ok' => true, 'conv_id' => (int) $conv_id]);
	}

	protected function search_users()
	{
		if (!$this->can_dm())
		{
			return $this->error('JAUNTYM_M_ERR_DM', 403);
		}

		$raw = trim($this->request->variable('q', '', true));
		// The request service HTML-escapes input; count the characters the member typed.
		if (utf8_strlen(html_entity_decode($raw, ENT_COMPAT, 'UTF-8')) < max(1, (int) $this->config['jauntym_msgr_minsearch']))
		{
			return new JsonResponse(['ok' => true, 'users' => []]);
		}

		// Usernames cannot contain characters outside the basic multilingual plane (emoji),
		// and some databases refuse them in a comparison with the username column.
		$q = utf8_clean_string($raw);
		if ($q === '' || preg_match('/[\x{10000}-\x{10FFFF}]/u', $q))
		{
			return new JsonResponse(['ok' => true, 'users' => []]);
		}

		// Listing members by part of their name is what the memberlist's live search
		// does, so it needs the same permission. Without it only an exact username
		// finds a member, as when typing a recipient into a private message.
		if ($this->auth->acl_gets('u_viewprofile', 'a_user', 'a_useradd', 'a_userdel'))
		{
			$match = $this->db->sql_like_expression($this->db->get_any_char() . $q . $this->db->get_any_char());
		}
		else
		{
			$match = "= '" . $this->db->sql_escape($q) . "'";
		}

		// Exclude members who have blocked me. Members I have blocked stay in the
		// results, so I can open the conversation again and unblock them.
		$exclude = ' AND user_id <> ' . (int) $this->uid;
		$blocked_by = $this->blocked_by_ids();
		if (!empty($blocked_by))
		{
			$exclude .= ' AND ' . $this->db->sql_in_set('user_id', $blocked_by, true);
		}

		$sql = 'SELECT user_id, username, user_avatar, user_avatar_type, user_avatar_width, user_avatar_height
			FROM ' . USERS_TABLE . '
			WHERE username_clean ' . $match . '
				AND ' . $this->db->sql_in_set('user_type', [USER_NORMAL, USER_FOUNDER]) . $exclude . '
			ORDER BY username_clean ASC';
		$result = $this->db->sql_query_limit($sql, 8);

		$users = [];
		while ($row = $this->db->sql_fetchrow($result))
		{
			$users[] = [
				'user_id' => (int) $row['user_id'],
				'name'    => $this->plain_name($row['username']),
				'avatar'  => $this->avatar($row),
			];
		}
		$this->db->sql_freeresult($result);

		return new JsonResponse(['ok' => true, 'users' => $users]);
	}

	protected function set_typing()
	{
		if (empty($this->config['jauntym_msgr_typing']))
		{
			return new JsonResponse(['ok' => true]);
		}

		$conv_id = $this->request->variable('conv_id', 0);
		if (!$this->is_member($conv_id))
		{
			return new JsonResponse(['ok' => true]);
		}

		// Blocking works in both directions: neither side's typing is recorded.
		$block = $this->block_state($this->partner_id($conv_id));
		if ($block['i_blocked'] || $block['blocked_me'])
		{
			return new JsonResponse(['ok' => true]);
		}

		$sql = 'UPDATE ' . $this->cu_table . '
			SET cu_typing_time = ' . (int) time() . '
			WHERE conv_id = ' . (int) $conv_id . ' AND user_id = ' . (int) $this->uid;
		$this->db->sql_query($sql);

		return new JsonResponse(['ok' => true]);
	}

	protected function read_conversation()
	{
		$conv_id = $this->request->variable('conv_id', 0);
		if (!$this->is_member($conv_id))
		{
			return $this->error('JAUNTYM_M_ERR_NOT_MEMBER', 403);
		}

		// The client sends the newest message it has put on screen, so a message that
		// arrives between rendering and this request is not marked read unseen.
		$this->mark_read($conv_id, $this->request->variable('upto', 0));

		return new JsonResponse(['ok' => true]);
	}

	protected function delete_message()
	{
		$msg_id = $this->request->variable('msg_id', 0);
		if ($msg_id <= 0)
		{
			return $this->error('JAUNTYM_M_ERR_GENERIC', 400);
		}

		$sql = 'SELECT m.conv_id
			FROM ' . $this->msg_table . ' m, ' . $this->cu_table . ' cu
			WHERE m.msg_id = ' . (int) $msg_id . '
				AND m.author_id = ' . (int) $this->uid . '
				AND cu.conv_id = m.conv_id
				AND cu.user_id = ' . (int) $this->uid;
		$result = $this->db->sql_query_limit($sql, 1);
		$conv_id = (int) $this->db->sql_fetchfield('conv_id');
		$this->db->sql_freeresult($result);

		if (!$conv_id)
		{
			return $this->error('JAUNTYM_M_ERR_NOT_MEMBER', 403);
		}

		$sql = 'UPDATE ' . $this->msg_table . '
			SET msg_deleted = ' . (int) time() . '
			WHERE msg_id = ' . (int) $msg_id;
		$this->db->sql_query($sql);

		// Return the placeholder so the client can update that one line in place.
		$render = $this->render_text(['msg_deleted' => 1]);

		return new JsonResponse(['ok' => true, 'msg_id' => (int) $msg_id, 'html' => $render['html']]);
	}

	protected function block($on)
	{
		$target = $this->request->variable('user_id', 0);
		if ($target <= 0 || $target === $this->uid)
		{
			return $this->error('JAUNTYM_M_ERR_GENERIC', 400);
		}

		if ($on)
		{
			$sql = 'SELECT user_id FROM ' . USERS_TABLE . '
				WHERE user_id = ' . (int) $target . '
					AND ' . $this->db->sql_in_set('user_type', [USER_NORMAL, USER_FOUNDER, USER_INACTIVE]);
			$result = $this->db->sql_query($sql);
			$found = (int) $this->db->sql_fetchfield('user_id');
			$this->db->sql_freeresult($result);

			if (!$found)
			{
				return $this->error('JAUNTYM_M_ERR_RECIPIENT', 400);
			}

			$sql = 'SELECT blocker_id FROM ' . $this->block_table . '
				WHERE blocker_id = ' . (int) $this->uid . ' AND blocked_id = ' . (int) $target;
			$result = $this->db->sql_query_limit($sql, 1);
			$exists = (bool) $this->db->sql_fetchrow($result);
			$this->db->sql_freeresult($result);

			if (!$exists)
			{
				// The pair is the table's primary key: if a second request got in first,
				// the member is blocked all the same.
				$sql = 'INSERT INTO ' . $this->block_table . ' ' . $this->db->sql_build_array('INSERT', [
					'blocker_id' => $this->uid,
					'blocked_id' => (int) $target,
					'block_time' => time(),
				]);
				$this->db->sql_return_on_error(true);
				$this->db->sql_query($sql);
				$this->db->sql_return_on_error(false);
			}
		}
		else
		{
			$sql = 'DELETE FROM ' . $this->block_table . '
				WHERE blocker_id = ' . (int) $this->uid . ' AND blocked_id = ' . (int) $target;
			$this->db->sql_query($sql);
		}

		return new JsonResponse(['ok' => true, 'blocked' => (bool) $on]);
	}

	protected function hide_conversation($hide)
	{
		$conv_id = $this->request->variable('conv_id', 0);
		if (!$this->is_member($conv_id))
		{
			return $this->error('JAUNTYM_M_ERR_NOT_MEMBER', 403);
		}

		$sql = 'UPDATE ' . $this->cu_table . '
			SET cu_hidden = ' . ($hide ? 1 : 0) . '
			WHERE conv_id = ' . (int) $conv_id . ' AND user_id = ' . (int) $this->uid;
		$this->db->sql_query($sql);

		return new JsonResponse(['ok' => true, 'conv_id' => (int) $conv_id]);
	}

	/* ----------------------------------------------------------------- *
	 *  Helpers
	 * ----------------------------------------------------------------- */

	protected function can_dm()
	{
		return (bool) $this->auth->acl_get('u_jauntym_dm');
	}

	protected function is_member($conv_id)
	{
		return (bool) $this->member_row($conv_id);
	}

	/**
	 * The current member's row in a conversation, or null if they are not in it.
	 */
	protected function member_row($conv_id)
	{
		$conv_id = (int) $conv_id;
		if ($conv_id <= 0)
		{
			return null;
		}

		$sql = 'SELECT cu_unread FROM ' . $this->cu_table . '
			WHERE conv_id = ' . (int) $conv_id . ' AND user_id = ' . (int) $this->uid;
		$result = $this->db->sql_query_limit($sql, 1);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		return $row ?: null;
	}

	/**
	 * Marks the conversation read up to message $upto (or the newest message when 0).
	 * The read position never moves backwards, and the unread count is recomputed
	 * from the other member's messages after it.
	 *
	 * The first UPDATE locks the member's row until the commit. A message being sent
	 * at the same moment increments cu_unread on that row inside its own transaction,
	 * so it either finished before the count below (and is counted) or waits until
	 * after the commit (and adds its one): the counter cannot lose a message.
	 */
	protected function mark_read($conv_id, $upto = 0)
	{
		$conv_id = (int) $conv_id;
		$upto    = (int) $upto;

		$sql = 'SELECT MAX(msg_id) AS m FROM ' . $this->msg_table . ' WHERE conv_id = ' . (int) $conv_id;
		$result = $this->db->sql_query($sql);
		$max = (int) $this->db->sql_fetchfield('m');
		$this->db->sql_freeresult($result);

		$target = ($upto > 0) ? min($upto, $max) : $max;
		$mine   = 'conv_id = ' . (int) $conv_id . ' AND user_id = ' . (int) $this->uid;

		$this->db->sql_transaction('begin');

		// The time is set before the id, so both conditions see the stored id whether
		// the database applies the assignments in order or all at once.
		$sql = 'UPDATE ' . $this->cu_table . '
			SET cu_last_read_time = CASE WHEN cu_last_read_id < ' . (int) $target . ' THEN ' . (int) time() . ' ELSE cu_last_read_time END,
				cu_last_read_id = CASE WHEN cu_last_read_id < ' . (int) $target . ' THEN ' . (int) $target . ' ELSE cu_last_read_id END
			WHERE ' . $mine;
		$this->db->sql_query($sql);

		$sql = 'SELECT cu_last_read_id FROM ' . $this->cu_table . ' WHERE ' . $mine;
		$result = $this->db->sql_query($sql);
		$read_id = (int) $this->db->sql_fetchfield('cu_last_read_id');
		$this->db->sql_freeresult($result);

		$sql = 'SELECT COUNT(msg_id) AS n FROM ' . $this->msg_table . '
			WHERE conv_id = ' . (int) $conv_id . '
				AND msg_id > ' . (int) $read_id . '
				AND author_id <> ' . (int) $this->uid;
		$result = $this->db->sql_query($sql);
		$unread = (int) $this->db->sql_fetchfield('n');
		$this->db->sql_freeresult($result);

		$sql = 'UPDATE ' . $this->cu_table . '
			SET cu_unread = ' . (int) $unread . '
			WHERE ' . $mine;
		$this->db->sql_query($sql);

		$this->db->sql_transaction('commit');
	}

	/**
	 * Read receipt and typing state of the other member. When either side has
	 * blocked the other, a neutral state is returned instead.
	 */
	protected function partner_state($conv_id, $blocked)
	{
		$state = ['read_id' => 0, 'read_time' => '', 'typing' => false];
		if ($blocked)
		{
			return $state;
		}

		$sql = 'SELECT cu_last_read_id, cu_last_read_time, cu_typing_time
			FROM ' . $this->cu_table . '
			WHERE conv_id = ' . (int) $conv_id . ' AND user_id <> ' . (int) $this->uid;
		$result = $this->db->sql_query_limit($sql, 1);
		$row = $this->db->sql_fetchrow($result);
		$this->db->sql_freeresult($result);

		if (!$row)
		{
			return $state;
		}

		$state['read_id']   = (int) $row['cu_last_read_id'];
		$state['read_time'] = $row['cu_last_read_time'] ? $this->user->format_date((int) $row['cu_last_read_time']) : '';
		if (!empty($this->config['jauntym_msgr_typing']))
		{
			$state['typing'] = ((int) $row['cu_typing_time'] > (time() - self::TYPING_WINDOW));
		}

		return $state;
	}

	protected function partner_id($conv_id)
	{
		$sql = 'SELECT user_id FROM ' . $this->cu_table . '
			WHERE conv_id = ' . (int) $conv_id . ' AND user_id <> ' . (int) $this->uid;
		$result = $this->db->sql_query_limit($sql, 1);
		$pid = (int) $this->db->sql_fetchfield('user_id');
		$this->db->sql_freeresult($result);

		return $pid;
	}

	protected function build_partner($pid, array $block)
	{
		if (!$pid)
		{
			return null;
		}

		$users = $this->load_users([$pid]);
		if (!isset($users[$pid]))
		{
			return null;
		}

		$u        = $users[$pid];
		$sessions = $this->load_sessions([$pid]);
		$presence = $this->presence($u, isset($sessions[$pid]) ? $sessions[$pid] : null, $block['i_blocked'] || $block['blocked_me']);

		return [
			'user_id'   => (int) $pid,
			'name'      => $this->plain_name($u['username']),
			'avatar'    => $this->avatar($u),
			'online'    => $presence['online'],
			'last_seen' => $presence['last_seen'],
			'i_blocked' => $block['i_blocked'],
		];
	}

	/**
	 * User rows keyed by user_id, with the columns needed for display and presence.
	 */
	protected function load_users(array $user_ids)
	{
		if (empty($user_ids))
		{
			return [];
		}

		// user_last_active only exists from phpBB 3.3.12.
		$last_active = phpbb_version_compare($this->config['version'], '3.3.12', '>=') ? ', user_last_active' : '';

		$sql = 'SELECT user_id, username, user_lastvisit, user_allow_viewonline' . $last_active . ',
				user_avatar, user_avatar_type, user_avatar_width, user_avatar_height
			FROM ' . USERS_TABLE . '
			WHERE ' . $this->db->sql_in_set('user_id', array_map('intval', $user_ids));
		$result = $this->db->sql_query($sql);

		$users = [];
		while ($row = $this->db->sql_fetchrow($result))
		{
			$users[(int) $row['user_id']] = $row;
		}
		$this->db->sql_freeresult($result);

		return $users;
	}

	/**
	 * Latest session time per user, and whether every session is visible. Mirrors
	 * memberlist.php: MIN(session_viewonline) means one hidden session hides them.
	 */
	protected function load_sessions(array $user_ids)
	{
		if (empty($user_ids))
		{
			return [];
		}

		$sql = 'SELECT session_user_id, MAX(session_time) AS session_time, MIN(session_viewonline) AS session_viewonline
			FROM ' . SESSIONS_TABLE . '
			WHERE ' . $this->db->sql_in_set('session_user_id', array_map('intval', $user_ids)) . '
			GROUP BY session_user_id';
		$result = $this->db->sql_query($sql);

		$sessions = [];
		while ($row = $this->db->sql_fetchrow($result))
		{
			$sessions[(int) $row['session_user_id']] = $row;
		}
		$this->db->sql_freeresult($result);

		return $sessions;
	}

	/**
	 * Online flag and "last seen" text, applying the same rules as the profile page
	 * (phpbb_show_profile()): a member who hides their online status is shown as
	 * offline with no last-seen time, unless the viewer has u_viewonline. Nothing is
	 * shown between members where either has blocked the other.
	 */
	protected function presence(array $u, $session, $blocked)
	{
		$presence = ['online' => false, 'last_seen' => ''];
		if ($blocked)
		{
			return $presence;
		}

		$can_view_hidden = $this->auth->acl_get('u_viewonline');
		$session_time    = $session ? (int) $session['session_time'] : 0;

		if (!empty($this->config['load_onlinetrack']) && $session)
		{
			$window = (int) $this->config['load_online_time'] * 60;
			$presence['online'] = (time() - $window < $session_time)
				&& (!empty($session['session_viewonline']) || $can_view_hidden);
		}

		if (!empty($u['user_allow_viewonline']) || $can_view_hidden)
		{
			$last = !empty($u['user_last_active']) ? (int) $u['user_last_active'] : ($session_time ?: (int) $u['user_lastvisit']);
			if ($last)
			{
				$presence['last_seen'] = $this->language->lang('JAUNTYM_M_LAST_SEEN', $this->user->format_date($last));
			}
		}

		return $presence;
	}

	protected function block_state($other)
	{
		$other = (int) $other;
		$state = ['i_blocked' => false, 'blocked_me' => false];
		if ($other <= 0)
		{
			return $state;
		}

		$sql = 'SELECT blocker_id, blocked_id FROM ' . $this->block_table . '
			WHERE (blocker_id = ' . (int) $this->uid . ' AND blocked_id = ' . (int) $other . ')
				OR (blocker_id = ' . (int) $other . ' AND blocked_id = ' . (int) $this->uid . ')';
		$result = $this->db->sql_query($sql);
		while ($row = $this->db->sql_fetchrow($result))
		{
			if ((int) $row['blocker_id'] === $this->uid)
			{
				$state['i_blocked'] = true;
			}
			else
			{
				$state['blocked_me'] = true;
			}
		}
		$this->db->sql_freeresult($result);

		return $state;
	}

	/**
	 * Ids of the members who have blocked the current member.
	 */
	protected function blocked_by_ids()
	{
		$ids = [];
		$sql = 'SELECT blocker_id FROM ' . $this->block_table . '
			WHERE blocked_id = ' . (int) $this->uid;
		$result = $this->db->sql_query($sql);
		while ($row = $this->db->sql_fetchrow($result))
		{
			$ids[] = (int) $row['blocker_id'];
		}
		$this->db->sql_freeresult($result);

		return $ids;
	}

	protected function all_block_ids()
	{
		$ids = [];
		$sql = 'SELECT blocker_id, blocked_id FROM ' . $this->block_table . '
			WHERE blocker_id = ' . (int) $this->uid . ' OR blocked_id = ' . (int) $this->uid;
		$result = $this->db->sql_query($sql);
		while ($row = $this->db->sql_fetchrow($result))
		{
			$other = ((int) $row['blocker_id'] === $this->uid) ? (int) $row['blocked_id'] : (int) $row['blocker_id'];
			$ids[$other] = $other;
		}
		$this->db->sql_freeresult($result);

		return array_values($ids);
	}

	/**
	 * Plain-text previews of the given messages, keyed by msg_id.
	 */
	protected function load_snippets(array $msg_ids)
	{
		if (empty($msg_ids))
		{
			return [];
		}

		$sql = 'SELECT msg_id, author_id, msg_text, bbcode_uid, bbcode_bitfield, bbcode_options, msg_deleted
			FROM ' . $this->msg_table . '
			WHERE ' . $this->db->sql_in_set('msg_id', array_map('intval', $msg_ids));
		$result = $this->db->sql_query($sql);

		$snippets = [];
		while ($row = $this->db->sql_fetchrow($result))
		{
			$snippets[(int) $row['msg_id']] = $this->format_snippet($row);
		}
		$this->db->sql_freeresult($result);

		return $snippets;
	}

	protected function format_snippet(array $row)
	{
		$mine = ((int) $row['author_id'] === $this->uid);

		if ((int) $row['msg_deleted'] > 0)
		{
			return ['text' => $this->language->lang('JAUNTYM_M_DELETED'), 'mine' => $mine];
		}

		$plain = generate_text_for_display($row['msg_text'], $row['bbcode_uid'], $row['bbcode_bitfield'], (int) $row['bbcode_options'], true);
		$plain = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($plain), ENT_QUOTES, 'UTF-8')));
		if (utf8_strlen($plain) > 48)
		{
			$plain = utf8_substr($plain, 0, 47) . '…';
		}

		return ['text' => $plain, 'mine' => $mine];
	}

	/**
	 * Canonical key for the direct conversation between two members. The column
	 * carries a unique index, so a pair can only ever have one direct conversation.
	 */
	protected function direct_key($a, $b)
	{
		$a = (int) $a;
		$b = (int) $b;

		return min($a, $b) . '_' . max($a, $b);
	}

	protected function find_direct($key)
	{
		$sql = 'SELECT conv_id FROM ' . $this->conv_table . "
			WHERE conv_key = '" . $this->db->sql_escape($key) . "'";
		$result = $this->db->sql_query_limit($sql, 1);
		$conv_id = (int) $this->db->sql_fetchfield('conv_id');
		$this->db->sql_freeresult($result);

		return $conv_id;
	}

	protected function find_or_create_direct($other)
	{
		$other = (int) $other;
		if ($other <= 0 || $other === $this->uid)
		{
			return 0;
		}

		$sql = 'SELECT user_id FROM ' . USERS_TABLE . '
			WHERE user_id = ' . (int) $other . '
				AND ' . $this->db->sql_in_set('user_type', [USER_NORMAL, USER_FOUNDER]);
		$result = $this->db->sql_query($sql);
		$exists = (int) $this->db->sql_fetchfield('user_id');
		$this->db->sql_freeresult($result);

		if (!$exists)
		{
			return 0;
		}

		$key   = $this->direct_key($this->uid, $other);
		$found = $this->find_direct($key);
		if ($found)
		{
			return $found;
		}

		$now = time();
		$this->db->sql_transaction('begin');

		$this->db->sql_return_on_error(true);
		$inserted = $this->db->sql_query('INSERT INTO ' . $this->conv_table . ' ' . $this->db->sql_build_array('INSERT', [
			'conv_type'      => 0,
			'conv_title'     => '',
			'conv_key'       => $key,
			'conv_created'   => $now,
			'conv_last_time' => $now,
		]));
		$this->db->sql_return_on_error(false);

		if (!$inserted)
		{
			// A concurrent request created this pair's conversation first and the
			// unique index rejected ours (phpBB has already rolled back). Use theirs.
			return $this->find_direct($key);
		}

		$conv_id = (int) $this->db->sql_nextid();

		$this->db->sql_multi_insert($this->cu_table, [
			['conv_id' => $conv_id, 'user_id' => $this->uid, 'cu_joined' => $now, 'cu_hidden' => 0],
			['conv_id' => $conv_id, 'user_id' => $other,     'cu_joined' => $now, 'cu_hidden' => 0],
		]);

		$this->db->sql_transaction('commit');

		return $conv_id;
	}

	protected function store_text($text, &$uid, &$bitfield, &$flags, &$warnings = [])
	{
		$uid = $bitfield = '';
		$flags = 0;
		$allow_bbcode  = !empty($this->config['jauntym_msgr_bbcode']);
		$allow_smilies = !empty($this->config['jauntym_msgr_smilies']);

		// The parser's messages come from the posting language file.
		$this->language->add_lang('posting');

		// Parsed in a mode of its own: in core's post mode the board's minimum and maximum
		// characters per post would apply to chat messages, and a message outside them would
		// come back unparsed. The messenger's own maximum length has already been checked.
		// The board's other limits for posts (font size, image size, smilies, links) are
		// kept: the parser reads them from 'max_<mode>_<limit>'. Assigning to the config
		// object this way only changes the value for this request.
		foreach (['font_size', 'img_height', 'img_width', 'smilies', 'urls'] as $limit)
		{
			$this->config['max_jauntym_msgr_' . $limit] = isset($this->config['max_post_' . $limit]) ? (int) $this->config['max_post_' . $limit] : 0;
		}

		$warnings = generate_text_for_storage($text, $uid, $bitfield, $flags, $allow_bbcode, true, $allow_smilies, true, true, true, true, 'jauntym_msgr');

		return $text;
	}

	/**
	 * The parser's warnings as one line of plain text for the member.
	 */
	protected function plain_warnings(array $warnings)
	{
		$lines = [];
		foreach ($warnings as $warning)
		{
			$lines[] = trim(html_entity_decode(strip_tags(str_replace(['<br />', '<br>'], ' ', $warning)), ENT_QUOTES, 'UTF-8'));
		}

		return implode(' ', array_filter($lines));
	}

	protected function render_text($row)
	{
		if ((int) $row['msg_deleted'] > 0)
		{
			return [
				'html'    => '<em class="jauntym-deleted">' . $this->language->lang('JAUNTYM_M_DELETED') . '</em>',
				'deleted' => true,
			];
		}

		return [
			'html'    => generate_text_for_display($row['msg_text'], $row['bbcode_uid'], $row['bbcode_bitfield'], (int) $row['bbcode_options'], true),
			'deleted' => false,
		];
	}

	/**
	 * phpBB stores usernames HTML-escaped; the scripts escape what they display, so
	 * hand them the plain name ("Tom & Jerry", not "Tom &amp; Jerry").
	 */
	protected function avatar(array $row)
	{
		// As in core templates, honour the viewer's "Display avatars" preference.
		if (!$this->user->optionget('viewavatars') || !function_exists('phpbb_get_user_avatar'))
		{
			return '';
		}

		return phpbb_get_user_avatar($row);
	}

	protected function plain_name($name)
	{
		return html_entity_decode($name, ENT_COMPAT, 'UTF-8');
	}

	protected function error($lang_key, $status = 400)
	{
		return new JsonResponse(['ok' => false, 'error' => $this->language->lang($lang_key)], $status);
	}
}
