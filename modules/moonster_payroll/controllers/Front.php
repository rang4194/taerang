<?php

namespace Rhymix\Modules\Moonster_Payroll\Controllers;

use BaseObject;
use Context;
use Rhymix\Modules\Moonster_Payroll\Models\Analyzer;
use Rhymix\Modules\Moonster_Payroll\Models\Board;
use Rhymix\Modules\Moonster_Payroll\Models\Config;
use Rhymix\Modules\Moonster_Payroll\Models\Db;
use Rhymix\Modules\Moonster_Payroll\Models\Dict;
use Rhymix\Modules\Moonster_Payroll\Models\Export;
use Rhymix\Modules\Moonster_Payroll\Models\GAuth;
use Rhymix\Modules\Moonster_Payroll\Models\Store;
use Rhymix\Modules\Moonster_Payroll\Models\Teams;
use Rhymix\Modules\Moonster_Payroll\Models\Job;
use Rhymix\Modules\Moonster_Payroll\Models\Prefs;
use Rhymix\Modules\Moonster_Payroll\Models\Sheet;
use Rhymix\Modules\Moonster_Payroll\Models\SheetSync;
use Rhymix\Modules\Moonster_Payroll\Models\Template;
use Rhymix\Modules\Moonster_Payroll\Models\Xlsx;

/**
 * 급여 화면 (지급월 기준)
 *
 *  1. 사업장 현황   : 시트 "2026" 탭에서 고른 지급월의 두 귀속월 블록(전달 귀속·그 달 귀속)을 읽어 사업장 목록
 *  2. 급여 파일 업로드 : 귀속월별 업로드 현황, 여러 파일 올리기 → 사업장 정하기, 처음 본 수당 확인
 *  분류 관리        : 수집 단어 / 메모 키워드 / 수당 항목 (고친 사람·시각 기록)
 *  사업장 상세       : 소득별 합계, 수당·공제 칩, 엑셀 받기(DB 확인), 시트 마감 표시(관리자, 본인 구글 계정) · 기존/팀스 양식(회원별 기억)
 *  내 구글 계정·설정·내 정보
 *
 * 시트 (0.17.1): 화면은 보관본만. [시트 업데이트하기](⟳)를 누른 회원 본인 구글 계정으로 읽어 바뀐 사업장을 고른 뒤 반영 (SheetDiff → SheetApply).
 * 뒤에서 10분마다 바뀜 확인만 (SheetCheck → 노란 줄, 다른 사람 업데이트 → 파란 알약).
 */
class Front extends Base
{
	/**
	 * 페이지 '접근' 권한을 막아 두어도 라이믹스 기본 로그인 화면 대신 이 모듈의 로그인 화면이 나오게 함.
	 * 실제 권한은 모든 동작에서 매니저 판정(_guard / isManagerUser)으로 따로 확인.
	 */
	public function init()
	{
		if (isset($this->grant) && is_object($this->grant) && empty($this->grant->access))
		{
			$this->grant->access = true;
		}
	}

	/** @var string 지급월 YYYYMM */
	protected $pay = '';

	/**
	 * 권한 확인 + 지급월 정하기 + 오래된 작업 기록 지우기
	 */
	protected function _guard(): ?BaseObject
	{
		if (!self::isManagerUser((int)$this->module_info->module_srl))
		{
			$logged_info = Context::get('logged_info');
			return new BaseObject(-1, $logged_info && $logged_info->member_srl ? lang('moonster_payroll.moonster_payroll_msg_not_permitted') : lang('moonster_payroll.moonster_payroll_msg_login_required'));
		}
		if (!Xlsx::isAvailable())
		{
			return new BaseObject(-1, lang('moonster_payroll.moonster_payroll_msg_no_zip'));
		}
		$pay = self::_ym((string)Context::get('pay'));
		if (!$pay)
		{
			// 처음에는 지난달 지급분 (이번 달에 신고하는 달)
			$pay = self::_ym((string)($_SESSION['moonster_payroll_pay'] ?? '')) ?: date('Ym', strtotime(date('Y-m-01') . ' -1 month'));
		}
		$this->pay = $pay;
		$_SESSION['moonster_payroll_pay'] = $pay;
		Job::cleanup();
		return null;
	}

	protected function _isAdmin(): bool
	{
		return self::isAdminUser();
	}

	protected function _job(): Job
	{
		return Job::load((int)Context::get('logged_info')->member_srl, $this->pay);
	}

	protected function _flash(string $type, string $text, array $details = []): void
	{
		$_SESSION['moonster_payroll_flash'] = ['type' => $type, 'text' => $text, 'details' => array_slice($details, 0, 50)];
	}

	protected function _payArg(): string
	{
		return substr($this->pay, 0, 4) . '-' . substr($this->pay, 4);
	}

	protected function _url(array $params = [], string $anchor = ''): string
	{
		$args = ['', 'mid', $this->module_info->mid, 'pay', $this->_payArg()];
		foreach ($params as $k => $v)
		{
			if ($v !== '' && $v !== null)
			{
				array_push($args, $k, $v);
			}
		}
		return getNotEncodedUrl(...$args) . ($anchor !== '' ? '#' . $anchor : '');
	}

	protected function _go(array $params = [], string $anchor = ''): void
	{
		$this->setRedirectUrl($this->_url($params, $anchor));
	}

	protected static function _ym(string $value): ?string
	{
		return preg_match('/^(20[0-9]{2})-?(0[1-9]|1[0-2])$/', trim($value), $m) ? $m[1] . $m[2] : null;
	}

	protected static function _arr($v): array
	{
		return is_array($v) ? $v : (is_object($v) ? (array)$v : []);
	}

	/** 구글 계정 연결 표가 없으면 최고관리자 화면에서 한 번 복구를 시도 */
	protected function _googleTableStatus(bool $is_super_admin): array
	{
		$rx_ready = Db::rxReady();
		$rx_error = '';
		if (!$rx_ready && $is_super_admin)
		{
			try
			{
				Job::protectRoot();
				$rx_error = Db::createTables();
			}
			catch (\Throwable $e)
			{
				$rx_error = $e->getMessage();
			}
			$rx_ready = Db::rxReady();
			if (!$rx_ready && $rx_error === '')
			{
				$rx_error = '표가 생성되지 않았어요.';
			}
		}
		return [$rx_ready, $rx_ready ? '' : $rx_error];
	}

	/**
	 * 화면
	 */
	public function dispMoonsterPayrollIndex()
	{
		// 모듈만 단독으로 쓰는 사이트라 로그인 화면을 모듈 안에 둠 (비로그인 → 로그인 폼, 권한 없음 → 안내 + 다른 계정)
		$logged_info = Context::get('logged_info');
		// QR 승인용으로 온 휴대폰이 이미 로그인돼 있으면 바로 승인 화면으로
		$qr_back = EventHandlers::qrApproveUrl((string)Context::get('qr'));
		if ($qr_back !== '' && $logged_info && $logged_info->member_srl)
		{
			$this->setRedirectUrl($qr_back);
			return;
		}
		if (!$logged_info || !$logged_info->member_srl || !self::isManagerUser((int)$this->module_info->module_srl))
		{
			return $this->_loginView($logged_info && $logged_info->member_srl);
		}
		if ($error = $this->_guard())
		{
			return $error;
		}
		$this->_pageClass();
		$is_admin = $this->_isAdmin();
		$view = (string)Context::get('view');
		$part = in_array(Context::get('part'), ['upload', 'saved'], true) ? (string)Context::get('part') : 'list';
		$bizno = preg_replace('/[^0-9]/', '', (string)Context::get('biz'));
		$screen = 'list';
		if ($bizno !== '')
		{
			$screen = 'detail';
		}
		elseif (in_array($view, ['dict', 'google', 'account'], true) || ($view === 'config' && $is_admin))
		{
			$screen = $view;
		}
		elseif ($part === 'upload' || $part === 'saved')
		{
			$screen = $part;
		}

		// 0.18.0: 급여 자료 DB 파일이 없으면 처음 설정 화면 (설정·내 계정 화면은 그대로)
		if (!Store::ready() && in_array($screen, ['list', 'upload', 'detail', 'dict', 'saved'], true))
		{
			$screen = 'setup';
		}
		$data = [];
		$member_srl = (int)$logged_info->member_srl;
		[$rx_ready, $rx_error] = $this->_googleTableStatus(($logged_info->is_admin ?? '') === 'Y');
		$gauth = $rx_ready ? GAuth::get($member_srl) : null;
		$config = Config::get();

		if ($screen === 'list' || $screen === 'upload' || $screen === 'detail')
		{
			$board = Board::list($this->pay);
			$data['sheet'] = [
				'error' => $board['error'], 'fetched' => $board['fetched'] ? date('m-d H:i', $board['fetched']) : '',
				'hash' => $board['hash'], 'hidden' => $board['hidden'], 'tab' => $board['tab'], 'mmemo_found' => $board['mmemo_found'],
			] + self::_sheetMeta($board['meta'], $board['fetched']);
			$data['attrs'] = $board['attrs'];
		}
		if ($screen === 'list' || $screen === 'upload')
		{
			$data['rows'] = $board['rows'];
		}
		if ($screen === 'upload')
		{
			$job = $this->_job();
			$data['pending'] = $this->_pendingList($job, $board);
			$data['unknown'] = $_SESSION['moonster_payroll_unknown'] ?? [];
			$data['unknown_attr'] = $_SESSION['moonster_payroll_unknown_attr'] ?? '';
			$data['teams'] = $this->_teamsTargets($board, $this->pay);
		}
		if ($screen === 'detail')
		{
			$row = Board::findRow($board, $bizno);
			$data['detail'] = Board::detail($bizno, $this->pay, $row);
			$data['detail']['gauth'] = $gauth !== null;
			$data['detail']['oauth_ready'] = GAuth::ready($config);
			$data['detail']['closed'] = $this->_closeState($bizno);
		}
		if ($screen === 'dict')
		{
			$tab = in_array((string)Context::get('tab'), Dict::KINDS, true) ? (string)Context::get('tab') : 'word';
			$data['dict'] = ['tab' => $tab, 'rows' => Dict::get($tab), 'exceptions' => $tab === 'allow' ? Dict::allowExceptions() : [], 'unknown' => $this->_dictUnknown($tab)];
			if ($tab === 'allow')
			{
				$data['dict']['exception_companies'] = array_column(Board::list($this->pay)['rows'], 'company', 'bizno');
			}
			$data['dict']['log'] = array_map(function ($l) {
				return ['nick' => (string)$l->nick, 'regdate' => (string)$l->regdate, 'changes' => json_decode((string)$l->detail, true)['changes'] ?? []];
			}, Db::logs('dict_' . $tab, '', 10));
		}
		if ($screen === 'google')
		{
			$data['google'] = [
				'ready' => GAuth::ready($config),
				'mine' => $gauth ? ['email' => (string)$gauth->email, 'connected' => (string)$gauth->connected, 'last_used' => (string)$gauth->last_used] : null,
				'all' => $is_admin ? array_map(function ($g) {
					return ['member_srl' => (int)$g->member_srl, 'name' => (string)($g->nick_name ?: $g->user_id), 'email' => (string)$g->email, 'connected' => (string)$g->connected, 'last_used' => (string)$g->last_used];
				}, GAuth::all()) : null,
			];
		}
		if ($screen === 'config')
		{
			$data['settings'] = $this->_settings($config);
		}
		if ($screen === 'saved')
		{
			$data['saved'] = ['from' => $this->pay, 'to' => $this->pay, 'rows' => $this->_savedRows($this->pay, $this->pay), 'types' => Export::LABELS, 'blocked' => Export::BLOCKED];
		}
		if ($screen === 'setup')
		{
			$data['store'] = Store::info();
		}
		if ($screen === 'account')
		{
			$data['account'] = $this->_account($logged_info);
		}

		$data['me'] = ['srl' => $member_srl, 'gauth' => $gauth ? (string)$gauth->email : '', 'gauth_on' => $gauth !== null, 'oauth_ready' => GAuth::ready($config), 'sheet_ready' => Config::isReady($config)];
		$data['prefs'] = Prefs::get($member_srl);
		if ($screen === 'upload' && in_array(Context::get('upload_mode'), ['teams', 'excel'], true))
		{
			$data['prefs']['upload_mode'] = (string)Context::get('upload_mode');
		}
		$data['colors'] = Dict::COLORS;
		$data['statuses'] = Dict::STATUSES;
		$data['allow_types'] = Dict::ALLOW_TYPES;
		$data['version'] = self::_version();

		Context::set('mp_screen', $screen);
		Context::set('mp_data', $data);
		Context::set('mp_json', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
		Context::set('mp_pay', $this->_payArg());
		Context::set('mp_pay_raw', $this->pay);
		Context::set('mp_attrs', Sheet::attrsForPay($this->pay));
		Context::set('mp_is_admin', $is_admin);
		Context::set('mp_gauth', $gauth ? (string)$gauth->email : '');
		$reason = self::managerReason((int)$this->module_info->module_srl);
		Context::set('mp_role', $is_admin ? '관리자' : (strncmp($reason, 'group:', 6) === 0 ? substr($reason, 6) : '사용자'));
		Context::set('mp_logout', getUrl('', 'mid', $this->module_info->mid, 'act', 'dispMemberLogout'));
		Context::set('mp_tables_ready', $rx_ready);
		Context::set('mp_rx_error', $rx_ready ? '' : $rx_error);
		Context::set('mp_store_error', Store::ready() ? '' : Store::error());
		Context::set('flash', $_SESSION['moonster_payroll_flash'] ?? null);
		unset($_SESSION['moonster_payroll_flash']);

		// 개인 급여 화면이라 브라우저·프록시 캐시 금지
		header('Cache-Control: no-store, private');
		$this->setTemplatePath($this->getSkinPath());
		$this->setTemplateFile('index');
	}

	/**
	 * 한꺼번에 올린 뒤 사업장 정하기를 기다리는 파일
	 */
	protected function _pendingList(Job $job, array $board): array
	{
		$by = [];
		foreach ($board['rows'] as $r)
		{
			$by[$r['bizno']] = $r;
		}
		$list = [];
		foreach ($job->state['pending'] as $n => $pf)
		{
			$t = $by[$pf['guess']] ?? null;
			$list[] = [
				'n' => (int)$n,
				'name' => (string)$pf['name'],
				'how' => (string)$pf['how'],
				'attr' => (string)($pf['attr'] ?? ''),
				'value' => $pf['guess'] !== '' ? Analyzer::formatBizno($pf['guess']) . ' ' . ($t['company'] ?? $pf['company'] ?? '') : '',
				'in_sheet' => $t !== null,
				'replace' => $pf['guess'] !== '' && Db::getFile($pf['guess'], (string)($pf['attr'] ?? '')) !== null,
				'exist' => $pf['guess'] !== '' ? Db::fileInfo($pf['guess'], (string)($pf['attr'] ?? '')) : null,
				'plan' => array_values((array)($pf['plan'] ?? [])),
				'sugg' => self::_suggShown($pf),
				'sugg_none' => empty($pf['sugg']) && $pf['guess'] === '',
			];
		}
		return $list;
	}

	/**
	 * 주민번호 추천 중 보여 줄 것: 파일 이름으로 찾은 곳이 1순위와 같으면 안 보임, 다르면 찾은 곳을 빼고 보임
	 */
	protected static function _suggShown(array $pf): array
	{
		$list = array_values((array)($pf['sugg'] ?? []));
		$guess = (string)($pf['guess'] ?? '');
		if ($guess !== '' && $list && $list[0]['bizno'] === $guess)
		{
			return [];
		}
		return array_values(array_filter($list, function ($x) use ($guess) { return $x['bizno'] !== $guess; }));
	}

	/**
	 * 분류 관리 맨 위 "미분류 단어 / 처음 본 수당"
	 */
	protected function _dictUnknown(string $tab): array
	{
		$out = [];
		if ($tab === 'word')
		{
			$board = Board::list($this->pay);
			foreach ($board['rows'] as $r)
			{
				foreach ($r['cells'] as $c)
				{
					if ($c['status'] === '미분류')
					{
						$out[$c['word']] = ($out[$c['word']] ?? 0) + 1;
					}
				}
			}
		}
		elseif ($tab === 'allow')
		{
			foreach (Db::all("SELECT p.items FROM moonster_payroll_person AS p WHERE p.income_type = 'wage' AND p.file_srl IN (SELECT file_srl FROM moonster_payroll_file WHERE attr_ym IN (?, ?))", Sheet::attrsForPay($this->pay)) as $row)
			{
				$p = json_decode((string)$row->items, true) ?: [];
				foreach ($p['pay_items'] ?? [] as [$k, $v])
				{
					if ((int)$v > 0 && Dict::allowType((string)$k) === '')
					{
						$out[(string)$k] = ($out[(string)$k] ?? 0) + 1;
					}
				}
			}
		}
		arsort($out);
		$list = [];
		foreach ($out as $w => $n)
		{
			$list[] = ['w' => (string)$w, 'n' => $n];
		}
		return $list;
	}

	protected function _settings(object $config): array
	{
		$tab = (string)Context::get('tab');
		if (!in_array($tab, ['page', 'store', 'sheet', 'teams', 'access', 'saves'], true))
		{
			$tab = 'page';
		}
		// 연결 확인: 내 구글 계정으로 이 지급월 탭을 읽어 봄 (보관본에는 안 넣음)
		$check = null;
		if ($tab === 'sheet' && Config::isReady($config) && Context::get('check') === 'Y')
		{
			try
			{
				$tok = GAuth::accessToken($config, (int)Context::get('logged_info')->member_srl);
				$sheet = (new Sheet($config))->forPay($this->pay)->withToken($tok['token']);
				$r = $sheet->useData($sheet->fetch())->payTargets($this->pay);
				$check = ['ok' => true, 'text' => '읽기 성공 · ' . $tok['email'] . ' · 탭 ' . $r['tab'] . ' · ' . (int)substr($this->pay, 4) . '월 지급 사업장 ' . count($r['rows']) . '곳 (수집 칸 빈 ' . $r['hidden'] . '곳 숨김) · 화면 반영은 ⟳ 시트 업데이트하기로'];
			}
			catch (\Exception $e)
			{
				$check = ['ok' => false, 'text' => $e->getMessage()];
			}
		}
		$groups = [];
		if ($tab === 'access')
		{
			foreach (\MemberModel::getGroups() ?: [] as $g)
			{
				if (($g->is_admin ?? 'N') === 'Y')
				{
					continue;
				}
				$groups[] = ['srl' => (int)$g->group_srl, 'title' => Context::replaceUserLang((string)$g->title),
					'on' => in_array((int)$g->group_srl, $config->manager_groups, true), 'admin' => in_array((int)$g->group_srl, $config->admin_groups, true)];
			}
		}
		$tpls = [];
		foreach (Template::all() as $type => $t)
		{
			$tpls[] = ['type' => $type, 'label' => Export::LABELS[$type], 'name' => Export::LABELS[$type] . ' 양식.xlsx', 'uploaded' => $t['file'] ? ['filename' => $t['file']['filename'], 'at' => date('Y-m-d H:i', (int)$t['file']['uploaded'])] : null,
				'download' => $this->_url(['act' => 'dispMoonsterPayrollTemplate', 'type' => $type])];
		}
		// 저장 기록 (기본 10건 · 50·100·500·1000건까지)
		$saves = null;
		$n = 10;
		if ($tab === 'saves')
		{
			$n = (int)Context::get('n');
			if (!in_array($n, [10, 50, 100, 500, 1000], true))
			{
				$n = 10;
			}
			$saves = Db::saveLogs($n);
		}
		return [
			'tab' => $tab,
			'store' => $tab === 'store' ? Store::info() : null,
			'teams' => $tab === 'teams' ? Teams::settings() : null,
			'saves' => $saves,
			'saves_n' => $n,
			'page_title' => (string)Context::get('mp_title'),
			'sheet_id' => $config->sheet_id,
			'sheet_tab' => $config->sheet_tab,
			'check' => $check,
			'groups' => $groups,
			'use_signup' => $config->use_signup,
			'site_join' => (\MemberModel::getMemberConfig()->enable_join ?? 'N') === 'Y',
			'templates' => $tpls,
			'biz_day_prev' => $config->biz_day_prev,
			'biz_day_cur' => $config->biz_day_cur,
			'oauth_client_id' => $config->oauth_client_id,
			'oauth_secret_saved' => $config->oauth_secret_enc !== '',
			'oauth_redirect' => $this->_redirectUri(),
		];
	}

	protected function _account(object $logged_info): array
	{
		$tab = Context::get('tab') === 'password' ? 'password' : 'email';
		$member_config = \MemberModel::getMemberConfig();
		$strength = (string)($member_config->password_strength ?: 'normal');
		Context::loadLang(\RX_BASEDIR . 'modules/member/lang');
		$rules = lang('about_password_strength');
		$me = \MemberModel::getMemberInfoByMemberSrl((int)$logged_info->member_srl);
		$typed = (string)($_SESSION['moonster_payroll_typed_email'] ?? '');
		unset($_SESSION['moonster_payroll_typed_email']);
		return [
			'tab' => $tab,
			'email' => (string)($me->email_address ?? ''),
			'user_id' => (string)($me->user_id ?? ''),
			'email_login' => in_array('email_address', (array)($member_config->identifiers ?? ['user_id', 'email_address']), true),
			'rule' => (is_array($rules) || $rules instanceof \ArrayAccess) ? (string)($rules[$strength] ?? '') : '',
			'others_out' => ($member_config->password_change_invalidate_other_sessions ?? 'N') === 'Y',
			'typed' => $typed,
		];
	}

	/**
	 * 레이아웃 없이 모듈만 쓰는 페이지면 body 에 mp-page (바탕색·여백을 스킨이 맡음)
	 */
	protected function _pageClass(): void
	{
		$title = trim(Context::replaceUserLang((string)($this->module_info->browser_title ?? '')));
		if ($title === '' || $title === '급여 엑셀 변환')
		{
			$title = lang('moonster_payroll.moonster_payroll_title');
		}
		Context::set('mp_title', $title);
		Context::setBrowserTitle($title);
		if ((int)($this->module_info->layout_srl ?? 0) <= 0)
		{
			Context::addBodyClass('mp-page');
		}
	}

	protected function _loginView(bool $denied)
	{
		$this->_pageClass();
		Context::addBodyClass('mp-page-login');
		// 로그인 뒤 보던 신고월로 돌아가게
		$ym = self::_ym((string)Context::get('ym'));
		$here = $ym ? getNotEncodedUrl('', 'mid', $this->module_info->mid, 'ym', substr($ym, 0, 4) . '-' . substr($ym, 4)) : getNotEncodedUrl('', 'mid', $this->module_info->mid);
		// 휴대폰으로 QR 을 찍고 온 경우: 로그인 뒤 QR 승인 화면(숫자 누르기)으로
		$qr_back = $denied ? '' : EventHandlers::qrApproveUrl((string)Context::get('qr'));
		if ($qr_back !== '')
		{
			$here = $qr_back;
		}
		Context::set('mp_qr_req', $qr_back !== '');
		Context::set('mp_denied', $denied);
		Context::set('mp_here', $here);
		Context::set('mp_logout', getUrl('', 'mid', $this->module_info->mid, 'act', 'dispMemberLogout'));
		$member_config = \MemberModel::getMemberConfig();
		$ids = $member_config->identifiers ?? ['user_id'];
		Context::set('mp_id_label', in_array('user_id', (array)$ids) ? (in_array('email_address', (array)$ids) ? '아이디 또는 이메일' : '아이디') : '이메일');
		// 로그인 실패 글자 (회원 모듈이 error_return_url 로 돌려보낼 때 남김)
		$msg = '';
		if (Context::get('XE_VALIDATOR_ID') === 'moonster_payroll/login' && (int)Context::get('XE_VALIDATOR_ERROR') < 0)
		{
			$msg = (string)Context::get('XE_VALIDATOR_MESSAGE');
		}
		Context::set('mp_login_error', $msg);
		$signup = '';
		if (!$denied && Config::get()->use_signup === 'Y' && ($member_config->enable_join ?? 'N') === 'Y')
		{
			$signup = getUrl('', 'mid', $this->module_info->mid, 'act', 'dispMemberSignUpForm');
		}
		Context::set('mp_signup', $signup);
		// 몬스터 QR 로그인 모듈이 설치(테이블 있음)·사용 중이면 PC 에 'QR 로그인' (휴대폰은 CSS 로 숨김)
		$qr = false;
		if (!$denied && $qr_back === '' && is_dir(\RX_BASEDIR . 'modules/moonster_qrlogin') && class_exists('\Rhymix\Modules\Moonster_qrlogin\Models\Config'))
		{
			try
			{
				$qr = \Rhymix\Modules\Moonster_qrlogin\Models\Config::isEnabled() && \Rhymix\Framework\DB::getInstance()->isTableExists('moonster_qrlogin_token');
			}
			catch (\Throwable $e)
			{
				$qr = false;
			}
		}
		Context::set('mp_qr', $qr);
		header('Cache-Control: no-store, private');
		$this->setTemplatePath($this->getSkinPath());
		$this->setTemplateFile('login');
	}

	/**
	 * 파일명으로 사업장 짐작: 사업자번호 10자리 → 시트 업체명이 파일명에 들어 있는지
	 */
	protected static function _guess(string $filename, array $targets): array
	{
		$base = preg_replace('/\.xlsx$/i', '', basename($filename));
		$parsed = Analyzer::parseFileName($filename);
		$company = $parsed['company'] ?? '';
		if (preg_match('/(?<![0-9])([0-9]{3})-?([0-9]{2})-?([0-9]{5})(?![0-9])/', $base, $m))
		{
			return ['bizno' => $m[1] . $m[2] . $m[3], 'how' => 'no', 'company' => $company];
		}
		$norm = Analyzer::normName($base);
		$best = '';
		$best_len = 0;
		$tie = false;
		foreach ($targets as $bizno => $row)
		{
			$c = Analyzer::normName((string)$row['company']);
			if (mb_strlen($c) < 2 || mb_strpos($norm, $c) === false)
			{
				continue;
			}
			if (mb_strlen($c) > $best_len)
			{
				$best = (string)$bizno;
				$best_len = mb_strlen($c);
				$tie = false;
			}
			elseif (mb_strlen($c) === $best_len)
			{
				$tie = true;
			}
		}
		if ($best !== '' && !$tie)
		{
			return ['bizno' => $best, 'how' => 'name', 'company' => $company];
		}
		return ['bizno' => '', 'how' => '', 'company' => $company ?: $base];
	}

	protected function _targetMap(): array
	{
		$map = [];
		foreach (Board::list($this->pay)['rows'] as $row)
		{
			$map[$row['bizno']] = $row;
		}
		return $map;
	}

	/**
	 * $_FILES[name] (multiple) → [[name,tmp_name,size,error], ...]
	 */
	protected static function _files(string $field): array
	{
		$f = $_FILES[$field] ?? null;
		if (!$f || !isset($f['name']))
		{
			return [];
		}
		if (!is_array($f['name']))
		{
			return (string)$f['name'] === '' ? [] : [$f];
		}
		$list = [];
		foreach ($f['name'] as $i => $name)
		{
			if ((string)$name === '')
			{
				continue;
			}
			$list[] = ['name' => $name, 'tmp_name' => $f['tmp_name'][$i], 'size' => $f['size'][$i], 'error' => $f['error'][$i]];
		}
		return $list;
	}

	/**
	 * 한꺼번에 올린 파일 미리 보기: 탭마다 읽을 소득 + 주민번호로 사업장 추천
	 *  추천 = 이 파일 직원 주민번호가 지난달(없으면 두 달 전) 저장 자료의 어느 사업장에 있었는지, 많이 겹치는 순 최대 3곳
	 */
	protected function _inspect(string $path, string $attr, array $targets): array
	{
		$out = ['plan' => [], 'sugg' => []];
		try
		{
			$sheets = Xlsx::read($path);
			$out['plan'] = Analyzer::sheetPlan($sheets);
			$a = Analyzer::analyze($path, [$attr], '');
		}
		catch (\Exception $e)
		{
			return $out;
		}
		$rrns = [];
		foreach ($a['tabs'] as $tab)
		{
			foreach ($tab['people'] as $p)
			{
				$r = preg_replace('/[^0-9]/', '', (string)($p['rrn_full'] ?? ''));
				if (strlen($r) === 13)
				{
					$rrns[$r] = true;
				}
			}
		}
		if (!$rrns || strlen($attr) !== 6)
		{
			return $out;
		}
		$base = mktime(0, 0, 0, (int)substr($attr, 4, 2), 1, (int)substr($attr, 0, 4));
		foreach ([1, 2] as $back)
		{
			$index = Db::rrnIndex(date('Ym', strtotime("-{$back} month", $base)));
			if (!$index)
			{
				continue;
			}
			$hit = [];
			$names = [];
			foreach (array_keys($rrns) as $r)
			{
				foreach ($index[$r] ?? [] as $bizno => $company)
				{
					$hit[$bizno] = ($hit[$bizno] ?? 0) + 1;
					$names[$bizno] = $company;
				}
			}
			arsort($hit);
			foreach (array_slice($hit, 0, 3, true) as $bizno => $n)
			{
				$bizno = (string)$bizno;
				$t = $targets[$bizno] ?? null;
				$out['sugg'][] = [
					'bizno' => $bizno,
					'value' => Analyzer::formatBizno($bizno) . ' ' . ($t && $t['company'] !== '' ? $t['company'] : $names[$bizno]),
					'company' => $t && $t['company'] !== '' ? $t['company'] : $names[$bizno],
					'hit' => $n,
					'total' => count($rrns),
					'back' => $back,
				];
			}
			break;
		}
		return $out;
	}

	/**
	 * 사업장 정하기 줄에서 고른 탭별 소득 → Analyzer 선택값 (안 보냈으면 null = 자동)
	 * @return array [선택값|null, 같은 소득 탭이 둘 이상인데 합치기를 안 골랐으면 그 소득 이름]
	 */
	protected static function _tabChoice(array $pf, $posted, bool $merge): array
	{
		if (!is_array($posted) || empty($pf['plan']))
		{
			return [null, ''];
		}
		$choice = [];
		$seen = [];
		$dup = '';
		foreach ($pf['plan'] as $i => $row)
		{
			$t = (string)($posted[$i] ?? $row['type']);
			$t = isset(Analyzer::TABS[$t]) ? $t : '';
			$choice[(string)$row['sheet']] = $t;
			if ($t !== '')
			{
				if (isset($seen[$t]) && !$merge)
				{
					$dup = Analyzer::TABS[$t]['label'];
				}
				$seen[$t] = true;
			}
		}
		return [$choice, $dup];
	}

	/**
	 * 덮어쓰기 확인 (JSON): items = [{bizno, attr}] → 이미 저장된 것만 [{bizno, attr, at, nick, company, counts}]
	 */
	public function procMoonsterPayrollExisting()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$items = json_decode((string)Context::get('items'), true);
		$found = [];
		foreach (is_array($items) ? array_slice($items, 0, Job::MAX_FILES) : [] as $it)
		{
			$bizno = substr(preg_replace('/[^0-9]/', '', (string)($it['bizno'] ?? '')), 0, 10);
			$attr = self::_ym((string)($it['attr'] ?? '')) ?? '';
			if (strlen($bizno) !== 10 || $attr === '')
			{
				continue;
			}
			if ($info = Db::fileInfo($bizno, $attr))
			{
				$found[] = ['bizno' => $bizno, 'attr' => $attr] + $info;
			}
		}
		$this->add('found', $found);
	}

	/**
	 * 파일 하나 DB 에 넣기 (업체명: 시트 값 → 입력값 → 번호)
	 */
	protected function _put(Job $job, string $tmp, string $name, string $bizno, string $company, array $targets, string $attr, ?array $choice = null): array
	{
		$target = $targets[$bizno] ?? null;
		if ($target && $target['company'] !== '' && empty($target['extra']))
		{
			$company = $target['company'];
		}
		$company = $company !== '' ? $company : Analyzer::formatBizno($bizno);
		$file = Db::getFile($bizno, $attr);
		$had = $file !== null;
		$expected = (int)($file->file_srl ?? 0);
		if (($file->source ?? '') === 'teams')
		{
			$replacements = json_decode((string)Context::get('replace_teams'), true);
			if ((int)($replacements[$bizno . $attr] ?? 0) !== $expected)
			{
				throw new \RuntimeException('팀스 자료가 있어요. 엑셀로 바꿀지 먼저 골라 주세요.');
			}
		}
		$analysis = $job->storePut($tmp, $name, $bizno, $company, $attr, $choice, $expected);
		Db::batchLog('excel', ['bizno' => $bizno, 'company' => $company, 'attr' => $attr, 'how' => $had ? 'replace' : 'new', 'filename' => $name]);
		return $analysis;
	}

	/**
	 * 방금 올린 파일들에서 처음 본 수당 → 업로드 화면 위 "확인 필요" 창
	 */
	protected function _rememberUnknown(array $analyses, string $attr): void
	{
		$found = Board::unknownAllowances($analyses);
		$list = [];
		foreach ($found as $w => $n)
		{
			$list[] = ['w' => (string)$w, 'n' => $n];
		}
		$_SESSION['moonster_payroll_unknown'] = $list;
		$_SESSION['moonster_payroll_unknown_attr'] = $attr;
	}

	/**
	 * 업로드
	 *  - 줄에서: target_bizno + 파일 1개 → 바로 그 사업장·귀속월
	 *  - 한꺼번에: 여러 파일 → 사업장 정하기 대기 (파일명으로 미리 짐작)
	 */
	public function procMoonsterPayrollUpload()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$files = self::_files('payroll_files');
		$back = Context::get('back') === 'detail' ? 'detail' : 'upload';
		$target_bizno = preg_replace('/[^0-9]/', '', (string)Context::get('target_bizno'));
		$attr = self::_ym((string)Context::get('attr_ym')) ?? '';
		$back_params = $back === 'detail' && $target_bizno !== '' ? ['biz' => $target_bizno] : ['part' => 'upload'];
		if (!$files)
		{
			$this->_flash('danger', lang('moonster_payroll.moonster_payroll_msg_file_required'));
			return $this->_go($back_params);
		}
		if ($attr === '')
		{
			$this->_flash('danger', lang('moonster_payroll.moonster_payroll_msg_month_required'));
			return $this->_go($back_params);
		}
		if (count($files) > Job::MAX_FILES)
		{
			$this->_flash('danger', sprintf(lang('moonster_payroll.moonster_payroll_msg_too_many'), Job::MAX_FILES));
			return $this->_go($back_params);
		}
		$targets = $this->_targetMap();
		$job = $this->_job();
		$label = (int)substr($attr, 4) . '월 귀속';

		// 줄에서 올리기
		if ($target_bizno !== '')
		{
			$f = $files[0];
			$name = basename((string)$f['name']);
			if ($why = Job::checkUpload($f))
			{
				$this->_flash('danger', $name . ' : ' . $why);
				return $this->_go($back_params);
			}
			try
			{
				$a = $this->_put($job, $f['tmp_name'], $name, $target_bizno, '', $targets, $attr);
				$this->_rememberUnknown([$a], $attr);
				$this->_flash('ok', sprintf(lang('moonster_payroll.moonster_payroll_msg_uploaded'), $name, ($targets[$target_bizno]['company'] ?? Analyzer::formatBizno($target_bizno)) . ' · ' . $label));
			}
			catch (\Exception $e)
			{
				$this->_flash('danger', $name . ' : ' . $e->getMessage());
			}
			return $this->_go($back_params);
		}

		// 한꺼번에: 고르기 대기
		$job->clearPending();
		$skipped = [];
		$n = 0;
		foreach ($files as $f)
		{
			$name = basename((string)$f['name']);
			if ($why = Job::checkUpload($f))
			{
				$skipped[] = $name . ' : ' . $why;
				continue;
			}
			$n++;
			if (!move_uploaded_file($f['tmp_name'], $job->pendingPath($n)))
			{
				$skipped[] = $name . ' : 저장 실패';
				continue;
			}
			$g = self::_guess($name, $targets);
			$look = $this->_inspect($job->pendingPath($n), $attr, $targets);
			$job->state['pending'][$n] = ['name' => $name, 'guess' => $g['bizno'], 'how' => $g['how'], 'company' => $g['company'], 'attr' => $attr, 'plan' => $look['plan'], 'sugg' => $look['sugg']];
		}
		$job->save();
		if (!$job->state['pending'])
		{
			$this->_flash('danger', lang('moonster_payroll.moonster_payroll_msg_no_valid_file'), $skipped);
			return $this->_go(['part' => 'upload']);
		}
		$this->_flash($skipped ? 'warn' : 'ok', sprintf(lang('moonster_payroll.moonster_payroll_msg_pending'), count($job->state['pending'])), $skipped);
		return $this->_go(['part' => 'upload'], 'mp-pending');
	}

	/**
	 * 한꺼번에 올린 파일: 고른 사업장에 넣기 (빈칸이면 건너뜀)
	 */
	public function procMoonsterPayrollAssign()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$job = $this->_job();
		if (Context::get('cancel') === 'Y')
		{
			$job->clearPending();
			$job->save();
			return $this->_go(['part' => 'upload']);
		}
		$assign = self::_arr(Context::get('assign'));
		$attr_in = self::_arr(Context::get('attr'));
		$tabs_in = self::_arr(Context::get('tabs'));
		$merge_in = self::_arr(Context::get('merge'));
		$targets = $this->_targetMap();
		$ok = 0;
		$notes = [];
		$used = [];
		$analyses = [];
		$last_attr = '';
		// one = 그 파일 하나만 저장 (나머지는 그대로 대기)
		$one = Context::get('one');
		$one = ($one !== null && $one !== '' && ctype_digit((string)$one)) ? (int)$one : null;
		if ($one !== null && !isset($job->state['pending'][$one]))
		{
			$this->_flash('warn', '저장할 파일을 찾지 못했어요. 이미 저장했거나 24시간이 지나 지워졌을 수 있어요.', []);
			return $this->_go(['part' => 'upload']);
		}
		foreach ($job->state['pending'] as $n => $pf)
		{
			if ($one !== null && (int)$n !== $one)
			{
				continue;
			}
			$path = $job->pendingPath((int)$n);
			$digits = preg_replace('/[^0-9]/', '', (string)($assign[$n] ?? ''));
			if ($digits === '' && $one !== null)
			{
				$this->_flash('warn', $pf['name'] . ' : 넣을 사업장을 먼저 골라 주세요', []);
				return $this->_go(['part' => 'upload']);
			}
			if ($digits === '')
			{
				$notes[] = $pf['name'] . ' : 사업장을 고르지 않아 건너뜀';
				@unlink($path);
				continue;
			}
			$bizno = substr($digits, 0, 10);
			if (strlen($bizno) !== 10)
			{
				$notes[] = $pf['name'] . ' : 사업자번호 10자리가 아님 (' . $assign[$n] . ')';
				@unlink($path);
				continue;
			}
			$pf_attr = self::_ym((string)($attr_in[$n] ?? '')) ?? (string)($pf['attr'] ?? '');
			if ($pf_attr === '')
			{
				$notes[] = $pf['name'] . ' : 귀속월이 없어 건너뜀';
				@unlink($path);
				continue;
			}
			$skipTeams = json_decode((string)Context::get('skip_teams'), true);
			if (is_array($skipTeams) && in_array($bizno . $pf_attr, $skipTeams, true))
			{
				$notes[] = $pf['name'] . ' · 팀스 자료를 두고 건너뛰었어요.';
				@unlink($path);
				continue;
			}
			[$choice, $dup] = self::_tabChoice($pf, $tabs_in[$n] ?? null, ($merge_in[$n] ?? '') === 'Y');
			if ($dup !== '')
			{
				if ($one !== null)
				{
					$this->_flash('warn', $pf['name'] . ' : 두 탭이 모두 ' . $dup . '으로 골라져 있어요. [앞 탭만 읽기]나 [둘 다 합치기]를 골라 주세요', []);
					return $this->_go(['part' => 'upload'], 'mp-pending');
				}
				$notes[] = $pf['name'] . ' : 두 탭이 모두 ' . $dup . '이라 저장하지 않음 (다시 올려서 골라 주세요)';
				@unlink($path);
				continue;
			}
			if (isset($used[$bizno . $pf_attr]))
			{
				$notes[] = $pf['name'] . ' : ' . $used[$bizno . $pf_attr] . ' 과 같은 사업장·귀속월이라 나중 파일로 바꿈';
			}
			if (!isset($targets[$bizno]))
			{
				$notes[] = $pf['name'] . ' : 이 지급월 시트 목록에 없는 사업장 (목록 아래에 따로 표시)';
			}
			try
			{
				$typed = trim(preg_replace('/^[0-9\-\s]+/', '', (string)$assign[$n]));
				$analyses[] = $this->_put($job, $path, $pf['name'], $bizno, $typed !== '' ? $typed : (string)$pf['company'], $targets, $pf_attr, $choice);
				$used[$bizno . $pf_attr] = $pf['name'];
				$last_attr = $pf_attr;
				$ok++;
			}
			catch (\Exception $e)
			{
				$notes[] = $pf['name'] . ' : ' . $e->getMessage();
			}
		}
		if ($one !== null)
		{
			@unlink($job->pendingPath($one));
			unset($job->state['pending'][$one]);
		}
		else
		{
			$job->clearPending();
		}
		$job->save();
		$this->_rememberUnknown($analyses, $last_attr);
		$this->_flash($notes ? 'warn' : 'ok', sprintf(lang('moonster_payroll.moonster_payroll_msg_assigned'), $ok), $notes);
		return $this->_go(['part' => 'upload']);
	}

	/**
	 * 저장한 자료 하나 빼기 (사업장 × 귀속월)
	 */
	public function procMoonsterPayrollRemove()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$bizno = preg_replace('/[^0-9]/', '', (string)Context::get('bizno'));
		$attr = self::_ym((string)Context::get('attr_ym')) ?? '';
		$f = $attr !== '' ? Db::getFile($bizno, $attr) : null;
		if ($f)
		{
			Db::deleteFile($bizno, $attr);
			Db::log('remove', $bizno, ['attr' => $attr, 'filename' => (string)$f->filename, 'people' => (int)$f->people]);
			$this->_flash('ok', sprintf(lang('moonster_payroll.moonster_payroll_msg_removed'), (string)$f->company . ' · ' . (int)substr($attr, 4) . '월 귀속'));
		}
		return $this->_go(['biz' => $bizno]);
	}

	/**
	 * 저장한 자료의 귀속월 바꾸기
	 */
	public function procMoonsterPayrollSetAttr()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$bizno = preg_replace('/[^0-9]/', '', (string)Context::get('bizno'));
		$from = self::_ym((string)Context::get('from_ym')) ?? '';
		$to = self::_ym((string)Context::get('attr_ym')) ?? '';
		try
		{
			if ($from === '' || $to === '')
			{
				throw new \Exception('귀속월을 다시 골라 주세요.');
			}
			if ($from !== $to)
			{
				Db::moveFile($bizno, $from, $to);
				Db::log('move', $bizno, ['from' => $from, 'to' => $to]);
			}
			$in = in_array($to, Sheet::attrsForPay($this->pay), true);
			$this->_flash($in ? 'ok' : 'warn', (int)substr($from, 4) . '월 귀속 → ' . substr($to, 0, 4) . '-' . substr($to, 4) . ' 귀속으로 바꿨습니다.' . ($in ? '' : ' 이 지급월 화면에서는 빠집니다.'));
		}
		catch (\Exception $e)
		{
			$this->_flash('danger', $e->getMessage());
		}
		return $this->_go(['biz' => $bizno]);
	}

	/**
	 * 분류 관리 저장 (한 탭 전체)
	 */
	public function procMoonsterPayrollDictSave()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$tab = in_array((string)Context::get('tab'), Dict::KINDS, true) ? (string)Context::get('tab') : 'word';
		$rows = json_decode((string)Context::get('rows'), true);
		if (!is_array($rows))
		{
			$this->_flash('danger', '저장할 내용을 읽지 못했습니다.');
			return $this->_go(['view' => 'dict', 'tab' => $tab]);
		}
		try
		{
			$changes = Dict::replace($tab, $rows);
			$this->_flash('ok', $changes ? '저장했어요 · ' . count($changes) . '곳 바뀜' : '바뀐 곳이 없어요.', $changes);
		}
		catch (\Exception $e)
		{
			$this->_flash('danger', $e->getMessage());
		}
		return $this->_go(['view' => 'dict', 'tab' => $tab]);
	}

	/**
	 * 한 줄만 분류 (현황·상세·업로드 화면에서 바로, JSON)
	 *  kind=word: name=단어, value=상태 / kind=allow: name=수당, value=종류 (여러 개면 items JSON)
	 */
	public function procMoonsterPayrollDictSet()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$kind = (string)Context::get('kind') === 'allow' ? 'allow' : 'word';
		$items = json_decode((string)Context::get('items'), true);
		if (!is_array($items))
		{
			$items = [['name' => (string)Context::get('name'), 'value' => (string)Context::get('value')]];
		}
		if ($kind === 'allow' && Context::get('scope') === 'exception')
		{
			$name = mb_substr(trim((string)Context::get('name')), 0, 200);
			$bizno = (string)Context::get('bizno');
			$value = (string)Context::get('value');
			$all = Context::get('delete_all') === 'Y';
			if ($name === '' || (!$all && !preg_match('/^[0-9]{10}$/D', $bizno))
				|| ($value !== '' && !in_array($value, Dict::ALLOW_TYPES, true)))
			{
				return new BaseObject(-1, '수당과 사업장을 확인해 주세요.');
			}
			Dict::changeAllowException($name, $bizno, $value, $all);
			return;
		}
		$allowed = $kind === 'allow' ? Dict::ALLOW_TYPES : Dict::STATUSES;
		$list = Dict::get($kind);
		$n = 0;
		foreach ($items as $it)
		{
			$name = trim((string)($it['name'] ?? ''));
			$value = (string)($it['value'] ?? '');
			if ($name === '' || !in_array($value, $allowed, true))
			{
				continue;
			}
			$hit = false;
			foreach ($list as &$r)
			{
				if ($r['name'] === $name)
				{
					$r['value'] = $value;
					$hit = true;
				}
			}
			unset($r);
			if (!$hit)
			{
				array_unshift($list, ['name' => $name, 'value' => $value, 'tags' => '', 'inc' => 'N']);
			}
			$n++;
		}
		if (!$n)
		{
			return new BaseObject(-1, '종류를 골라 주세요.');
		}
		Dict::replace($kind, $list);
		if ($kind === 'allow' && Context::get('clear_unknown') === 'Y')
		{
			unset($_SESSION['moonster_payroll_unknown']);
		}
		$this->add('saved', $n);
	}

	/**
	 * "처음 본 수당" 창 [나중에]
	 */
	public function procMoonsterPayrollUnknownLater()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		unset($_SESSION['moonster_payroll_unknown']);
		$this->add('ok', true);
	}

	/**
	 * 엑셀 만들기 (JSON): 만들어서 바로 다시 읽어 DB 와 비교 → 결과와 받기 표
	 *  type = wage|biz|daily, attrs = 귀속월 쉼표 (합산이면 두 개)
	 */
	public function procMoonsterPayrollExport()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$type = (string)Context::get('type');
		$bizno = preg_replace('/[^0-9]/', '', (string)Context::get('bizno'));
		if (!isset(Export::LABELS[$type]) || strlen($bizno) !== 10)
		{
			return new BaseObject(-1, '받을 엑셀을 다시 골라 주세요.');
		}
		if (in_array($type, Export::BLOCKED, true))
		{
			return new BaseObject(-1, Export::LABELS[$type] . ' 엑셀 만들기는 막혀 있습니다 (양식 준비 전).');
		}
		$row = Board::findRow(Board::list($this->pay), $bizno);
		$allowed = Board::exportAttrs($row, $this->pay);
		$attrs = array_values(array_unique(array_map('trim', explode(',', (string)Context::get('attrs')))));
		if (array_diff($attrs, $allowed))
		{
			return new BaseObject(-1, '이 지급월의 시트 수집 칸에 해당하는 자료만 받을 수 있어요.');
		}
		if (!$attrs)
		{
			return new BaseObject(-1, '귀속월을 다시 골라 주세요.');
		}
		$sets = [];
		$company = '';
		foreach ($attrs as $a)
		{
			$f = Db::getFile($bizno, $a);
			if (!$f)
			{
				continue;
			}
			$company = $company ?: (string)$f->company;
			$people = array_values(array_filter(Db::persons((int)$f->file_srl), function ($p) use ($type) { return $p['type'] === $type; }));
			if ($people)
			{
				$sets[$a] = $people;
			}
		}
		if (!$sets)
		{
			return new BaseObject(-1, '저장된 ' . Export::LABELS[$type] . ' 자료가 없습니다.');
		}
		if ($row && empty($row['extra']))
		{
			$company = $row['company'];
		}
		$config = Config::get();
		$job = $this->_job();
		$token = bin2hex(random_bytes(12));
		$dest = $job->dir('exports/') . $token . '.xlsx';
		try
		{
			$r = Export::build($type, $bizno, $company, $sets, $this->pay, $dest, $config->biz_day_prev, $config->biz_day_cur);
		}
		catch (\Exception $e)
		{
			@unlink($dest);
			return new BaseObject(-1, $e->getMessage());
		}
		$_SESSION['moonster_payroll_exports'][$token] = ['path' => $dest, 'filename' => $r['filename'], 'ok' => $r['ok'], 'checks' => $r['checks'], 'bizno' => $bizno, 'type' => $type, 'attrs' => array_keys($sets), 'time' => time()];
		$this->add('token', $token);
		$this->add('ok', $r['ok']);
		$this->add('checks', $r['checks']);
		$this->add('filename', $r['filename']);
		$this->add('url', $this->_url(['act' => 'dispMoonsterPayrollDownload', 'token' => $token]));
	}

	/**
	 * 만든 엑셀 받기 (한 번 받으면 서버에서 지움). DB 와 다른 파일이면 force=Y 일 때만 + 기록
	 */
	public function dispMoonsterPayrollDownload()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$token = preg_replace('/[^0-9a-f]/', '', (string)Context::get('token'));
		$e = $_SESSION['moonster_payroll_exports'][$token] ?? null;
		if (!$e || !is_file($e['path']) || time() - (int)$e['time'] > 1800)
		{
			return new BaseObject(-1, '받을 파일이 없습니다. 상세 화면에서 [엑셀 받기]를 다시 눌러 주세요.');
		}
		if (!$e['ok'])
		{
			if (Context::get('force') !== 'Y')
			{
				return new BaseObject(-1, 'DB와 다른 파일입니다. 상세 화면에서 확인 후 [그래도 받기]를 눌러 주세요.');
			}
			Db::log('export_mismatch', (string)$e['bizno'], ['type' => $e['type'], 'attrs' => $e['attrs'], 'filename' => $e['filename'], 'diff' => array_values(array_filter($e['checks'], function ($c) { return !$c['ok']; }))]);
		}
		unset($_SESSION['moonster_payroll_exports'][$token]);
		$data = (string)file_get_contents($e['path']);
		@unlink($e['path']);
		while (ob_get_level())
		{
			ob_end_clean();
		}
		header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
		$ascii = preg_replace('/[^A-Za-z0-9._~-]+/', '_', $e['filename']);
		header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($e['filename']));
		header('Content-Length: ' . strlen($data));
		header('Cache-Control: no-store, private');
		echo $data;
		exit;
	}

	/**
	 * 빈 양식 받기 (설정 화면)
	 */
	public function dispMoonsterPayrollTemplate()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$type = (string)Context::get('type');
		if (!isset(Export::LABELS[$type]) || !is_file(Export::templatePath($type)))
		{
			return new BaseObject(-1, '양식이 없습니다.');
		}
		$data = (string)file_get_contents(Export::templatePath($type));
		while (ob_get_level())
		{
			ob_end_clean();
		}
		header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
		header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode(Export::LABELS[$type] . ' 양식.xlsx'));
		header('Content-Length: ' . strlen($data));
		echo $data;
		exit;
	}

	/**
	 * 마감 표시 상태 (이 사업장, 마지막 기록 기준): [귀속월 => ['value','old','nick','at']]
	 */
	protected function _closeState(string $bizno): array
	{
		$state = [];
		foreach (array_reverse(Db::logs('', $bizno, 30)) as $l)
		{
			if (!in_array((string)$l->action, ['sheet_close', 'sheet_undo'], true))
			{
				continue;
			}
			$d = json_decode((string)$l->detail, true) ?: [];
			if (($d['pay'] ?? '') !== $this->pay)
			{
				continue;
			}
			foreach ($d['cells'] ?? [] as $c)
			{
				if ($l->action === 'sheet_close')
				{
					$state[$c['attr']] = ['value' => $c['value'], 'old' => $c['old'], 'nick' => (string)$l->nick, 'at' => (string)$l->regdate];
				}
				else
				{
					unset($state[$c['attr']]);
				}
			}
		}
		return $state;
	}

	/**
	 * 시트 마감 표시 / 되돌리기 (관리자, 본인 구글 계정, JSON)
	 *  - 쓰기 전에 그 칸을 다시 읽어 화면(보관본)에서 본 글자와 같은지 확인 (다른 사람이 먼저 고쳤으면 멈춤)
	 *  - 쓴 뒤 보관본의 그 칸만 바로 고침 (시트 전체를 다시 읽지 않음)
	 *  - 반기 사업장이면 반기마감, 익월 사업장이면 익월마감, 둘 다면 익월반기마감
	 */
	public function procMoonsterPayrollSheetClose()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		if (!$this->_isAdmin())
		{
			return new BaseObject(-1, '관리자만 시트에 마감 표시를 할 수 있습니다.');
		}
		$config = Config::get();
		$bizno = preg_replace('/[^0-9]/', '', (string)Context::get('bizno'));
		$undo = Context::get('undo') === 'Y';
		$want = array_map('trim', explode(',', (string)Context::get('attrs')));
		$board = Board::list($this->pay);
		$row = Board::findRow($board, $bizno);
		if (!$row || !empty($row['extra']))
		{
			return new BaseObject(-1, '시트에서 이 사업장 줄을 찾지 못했습니다.');
		}
		$member_srl = (int)Context::get('logged_info')->member_srl;
		try
		{
			$tok = GAuth::accessToken($config, $member_srl);
			$sheet = (new Sheet($config))->forPay($this->pay);
			$done = [];
			if ($undo)
			{
				$state = $this->_closeState($bizno);
				foreach ($row['cells'] as $c)
				{
					if (!in_array($c['attr'], $want, true) || !isset($state[$c['attr']]))
					{
						continue;
					}
					$a1 = $c['col'] . $row['sheet_row'];
					$now = Sheet::readCell($config->sheet_id, $board['tab'], $a1, $tok['token']);
					if ($now !== $state[$c['attr']]['value'])
					{
						throw new \Exception((int)substr($c['attr'], 4) . '월 귀속 칸이 그사이 "' . $now . '"(으)로 바뀌어 되돌리지 않았습니다.');
					}
					Sheet::writeCell($config->sheet_id, $board['tab'], $a1, $state[$c['attr']]['old'], $tok['token']);
					$sheet->patchCell((int)$row['sheet_row'], $c['col'], $state[$c['attr']]['old']);
					$done[] = ['attr' => $c['attr'], 'cell' => $a1, 'value' => $state[$c['attr']]['old'], 'old' => $now];
				}
			}
			else
			{
				$value = ($row['when'] === '익월' ? '익월' : '') . ($row['ob'] === '반기' ? '반기' : '') . '마감';
				foreach ($row['cells'] as $c)
				{
					if (!in_array($c['attr'], $want, true) || $c['status'] === '대상 아님' || $c['status'] === '')
					{
						continue;
					}
					$a1 = $c['col'] . $row['sheet_row'];
					$now = Sheet::readCell($config->sheet_id, $board['tab'], $a1, $tok['token']);
					if ($now !== $c['word'])
					{
						throw new \Exception((int)substr($c['attr'], 4) . '월 귀속 칸이 화면과 달라요 (시트: "' . $now . '"). 화면을 새로 고친 뒤 다시 눌러 주세요.');
					}
					Sheet::writeCell($config->sheet_id, $board['tab'], $a1, $value, $tok['token']);
					$sheet->patchCell((int)$row['sheet_row'], $c['col'], $value);
					$done[] = ['attr' => $c['attr'], 'cell' => $a1, 'value' => $value, 'old' => $now];
				}
			}
		}
		catch (\Exception $e)
		{
			return new BaseObject(-1, $e->getMessage());
		}
		if (!$done)
		{
			return new BaseObject(-1, '바꿀 칸이 없습니다.');
		}
		Db::log($undo ? 'sheet_undo' : 'sheet_close', $bizno, ['pay' => $this->pay, 'tab' => $board['tab'], 'google' => $tok['email'], 'cells' => $done]);
		$this->add('cells', $done);
		$this->add('at', date('H:i'));
	}

	/**
	 * 구글 OAuth 돌아올 주소 (구글 클라우드 콘솔에 그대로 등록)
	 */
	protected function _redirectUri(): string
	{
		// getFullUrl 은 &amp; 로 돌려줘서 구글에 등록한 주소와 달라짐 → 인코딩 안 한 주소
		return getNotEncodedFullUrl('', 'mid', $this->module_info->mid, 'act', 'dispMoonsterPayrollGoogleBack');
	}

	public function dispMoonsterPayrollGoogleStart()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$config = Config::get();
		if (!GAuth::ready($config))
		{
			$this->_flash('danger', '관리자가 설정 › 권한에서 구글 OAuth 클라이언트를 아직 넣지 않았습니다.');
			return $this->_go(['view' => 'google']);
		}
		$state = bin2hex(random_bytes(16));
		$_SESSION['moonster_payroll_oauth'] = ['state' => $state, 'pay' => $this->pay, 'time' => time(), 'back' => $this->_back()];
		$this->setRedirectUrl(GAuth::authUrl($config, $this->_redirectUri(), $state));
	}

	public function dispMoonsterPayrollGoogleBack()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$s = $_SESSION['moonster_payroll_oauth'] ?? null;
		unset($_SESSION['moonster_payroll_oauth']);
		if ($s && !empty($s['pay']))
		{
			$this->pay = $s['pay'];
		}
		if (!$s || !hash_equals((string)$s['state'], (string)Context::get('state')) || time() - (int)$s['time'] > 900)
		{
			$this->_flash('danger', '구글 연결 요청이 오래됐거나 맞지 않습니다. 다시 눌러 주세요.');
			return $this->_go(['view' => 'google']);
		}
		if ((string)Context::get('error') !== '')
		{
			$this->_flash('warn', '구글 연결을 취소했습니다.');
			return $this->_go($s['back'] ?? ['view' => 'google']);
		}
		try
		{
			$email = GAuth::connect(Config::get(), (int)Context::get('logged_info')->member_srl, (string)Context::get('code'), $this->_redirectUri());
			Db::log('google_connect', '', ['email' => $email]);
			$this->_flash('ok', '구글 계정을 연결했습니다' . ($email !== '' ? ': ' . $email : '') . '. 이제 오른쪽 위 ⟳ 로 시트를 업데이트할 수 있어요.');
		}
		catch (\Exception $e)
		{
			$this->_flash('danger', $e->getMessage());
		}
		return $this->_go($s['back'] ?? ['view' => 'google']);
	}

	/**
	 * 구글 연결·끊기 뒤 돌아갈 화면 (back_part / back_biz / back_view)
	 */
	protected function _back(): array
	{
		$back = [];
		foreach (['part', 'biz', 'view'] as $k)
		{
			$v = preg_replace('/[^0-9a-z_]/', '', (string)Context::get('back_' . $k));
			if ($v !== '')
			{
				$back[$k] = $v;
			}
		}
		return $back ?: ['view' => 'google'];
	}

	/**
	 * 연결 끊기 (본인, 관리자는 다른 회원 것도)
	 */
	public function procMoonsterPayrollGoogleDisconnect()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$me = (int)Context::get('logged_info')->member_srl;
		$target = (int)Context::get('member_srl') ?: $me;
		if ($target !== $me && !$this->_isAdmin())
		{
			return new BaseObject(-1, '다른 회원의 연결은 관리자만 끊을 수 있습니다.');
		}
		GAuth::disconnect($target);
		Db::log('google_disconnect', '', ['member_srl' => $target]);
		$this->_flash('ok', '구글 계정 연결을 끊었습니다.');
		return $this->_go($target === $me ? $this->_back() : ['view' => 'google']);
	}

	/**
	 * 설정 저장 (관리자): 기본(제목·양식·지급일) / 구글 시트 / 권한(그룹·OAuth)
	 */
	/**
	 * 급여 자료 DB 파일: 새로 만들기 / 연결 / 끊기 / 백업 / 예전 자료 옮기기 (관리자만)
	 */
	public function procMoonsterPayrollStore()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		if (!$this->_isAdmin())
		{
			return new BaseObject(-1, '관리자만 DB 파일을 바꿀 수 있습니다.');
		}
		$op = (string)Context::get('op');
		$path = trim((string)Context::get('db_path'));
		$this->_go(['view' => 'config', 'tab' => 'store']);
		if ($op === 'create' || $op === 'connect')
		{
			$err = $op === 'create' ? Store::create($path) : Store::connect($path);
			if ($err !== '')
			{
				$this->_flash('danger', $err);
				if (Context::get('from') === 'setup')
				{
					$this->_go([]);
				}
				return;
			}
			Sheet::clearCache();
			Db::log('store_' . $op, '', ['path' => $path]);
			$this->_flash('ok', $op === 'create' ? '빈 DB 파일을 만들고 연결했어요: ' . $path . ' · 설정 › 구글 시트를 확인하고 ⟳ 로 시트를 불러와 주세요' : 'DB 파일을 연결했어요: ' . $path);
			return;
		}
		if ($op === 'disconnect')
		{
			Store::disconnect();
			Sheet::clearCache();
			$this->_flash('ok', 'DB 파일 연결을 끊었어요. 파일은 지우지 않았어요');
			return;
		}
		try
		{
			if ($op === 'backup')
			{
				$b = Store::backup();
				$this->_flash('ok', '백업을 만들었어요: ' . $b['path']);
			}
			elseif ($op === 'import')
			{
				$r = Store::importOld();
				Db::log('store_import', '', $r);
				$this->_flash('ok', '예전 자료를 옮겼어요: 사업장×귀속월 ' . $r['files'] . '개 · ' . $r['people'] . '명 · 분류 ' . $r['dict'] . '줄 · 기록 ' . $r['logs'] . '줄' . ($r['skipped'] ? ' · 이미 있어서 건너뜀 ' . $r['skipped'] . '개' : ''));
			}
		}
		catch (\Exception $e)
		{
			$this->_flash('danger', $e->getMessage());
		}
	}


	/* ── 0.18.0 팀스 가져오기 (T-7) ── */

	/**
	 * 이 지급월에 가져올 곳: 시트 수집 칸에 글자가 있는 사업장 × 귀속월 (규칙이 '가져오지 않음'인 상태는 뺌)
	 */
	protected function _teamsTargets(array $board, string $pay): array
	{
		$ready = Store::ready();
		$out = ['pay' => $pay, 'attrs' => $board['attrs'], 'ready' => $ready && Teams::token() !== '',
			'error' => $board['error'], 'targets' => [], 'skipped' => 0, 'combined' => 0,
			'last' => $ready ? (json_decode(Store::getSetting('teams_last_' . $pay), true) ?: null) : null];
		foreach ($board['rows'] as $row)
		{
			$attrs = Board::liveAttrs($row);
			$out['combined'] += count($attrs) > 1 ? 1 : 0;
			foreach ($row['cells'] as $c)
			{
				if (!in_array($c['attr'], $board['attrs'], true))
				{
					continue;
				}
				if (!Board::isLiveCell($c))
				{
					$out['skipped'] += $c['status'] === '대상 아님' && $c['word'] !== '' ? 1 : 0;
					continue;
				}
				$out['targets'][] = ['bizno' => $row['bizno'], 'company' => $row['company'], 'state' => $row['state'],
					'attr' => $c['attr'], 'word' => $c['word'], 'status' => $c['status']];
			}
		}
		return $out;
	}

	public function procMoonsterPayrollTeamsTargets()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$pay = self::_ym((string)Context::get('teams_pay'));
		if (!$pay)
		{
			return new BaseObject(-1, '지급월을 다시 골라 주세요.');
		}
		$this->add('teams', $this->_teamsTargets(Board::list($pay), $pay));
	}

	/** 수집 칸 하나를 조회하고, 확인이 필요한 경우에만 teams_tmp에 둠 */
	public function procMoonsterPayrollTeamsFetch()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		if (!Store::ready())
		{
			return new BaseObject(-1, '급여 자료 DB 파일이 연결되지 않았어요.');
		}
		$bizno = preg_replace('/[^0-9]/', '', (string)Context::get('bizno'));
		$attr = self::_ym((string)Context::get('attr')) ?? '';
		if (strlen($bizno) !== 10 || $attr === '')
		{
			return new BaseObject(-1, '사업장·귀속월이 이상해요.');
		}
		$pay = self::_ym((string)Context::get('teams_pay')) ?? $this->pay;
		$target = null;
		$row = Board::findRow(Board::list($pay), $bizno);
		foreach ($row['cells'] ?? [] as $candidate)
		{
			if ($candidate['attr'] === $attr && Board::isLiveCell($candidate) && in_array($attr, Sheet::attrsForPay($pay), true))
			{
				$target = $candidate;
				break;
			}
		}
		if (!$target)
		{
			$this->add('kind', 'skip');
			$this->add('why', '시트 수집 칸의 규칙에 따라 가져오지 않아요.');
			return;
		}
		$company = $row['company'];
		$rule = Teams::ruleFor($target['word']);
		$member = $this->_me();
		$pdo = Store::pdo();
		if (Context::get('first') === 'Y')
		{
			$pdo->prepare('DELETE FROM teams_tmp WHERE regdate < ?')->execute([date('YmdHis', time() - 86400)]);
		}
		$r = Teams::fetch($bizno, $attr);
		
		if ($r['http'] !== 200 || !is_array($r['body']['data'] ?? null))
		{
			$failure = Teams::why($r, $attr);
			$this->add('kind', $failure[0]);
			$this->add('why', $failure[1]);
			if (!empty($failure[2]))
			{
				$this->add('request_id', $failure[2]);
			}
			return;
		}
		$data = $r['body']['data'];
		try
		{
			$analysis = Teams::analysis($data, $attr, $pay);
			$analysis['teams_response'] = $r['body'];
			$analysis['teams_response']['requestId'] ??= $r['request_id'];
			$analysis['snapshot_incomplete'] = Teams::snapshotIncomplete($data);
			$new = Teams::sums($analysis);
		}
		catch (\Throwable $e)
		{
			$this->add('kind', 'err');
			$this->add('why', '팀스 자료를 읽지 못했어요.');
			return;
		}
		$this->add('sums', $new);

		if (!$new)
		{
			$this->add('kind', 'none');
			$this->add('why', '팀스 마감 자료에 지급 줄이 없어요');
			return;
		}
		$file = Db::getFile($bizno, $attr);
		$oldTabs = [];
		if ($file && $file->source === 'teams')
		{
			foreach (Db::persons((int)$file->file_srl) as $person)
			{
				$oldTabs[$person['type']]['people'][] = $person;
			}
		}
		$old = Teams::sums(['tabs' => $oldTabs]);
		if ($file && $file->source === 'teams' && $old === $new)
		{
			$this->add('kind', 'same');
			$this->add('why', '저장된 자료와 인원·지급액·소득세가 같아요.');
			return;
		}
		$labels = Export::LABELS;
		if (!$file || $file->source === 'excel' || $rule === 'check')
		{
			try
			{
				Db::saveFile($member, $bizno, $attr, $company, '팀스 T-7', $analysis, (int)($file->file_srl ?? 0));
			}
			catch (\Exception $e)
			{
				$this->add('kind', 'err');
				$this->add('why', '저장하지 못했어요. 잠시 뒤 다시 눌러 주세요.');
				return;
			}
			Db::batchLog('teams', ['bizno' => $bizno, 'company' => $company, 'attr' => $attr, 'how' => $file ? 'replace' : 'new', 'filename' => '팀스 T-7'], (string)Context::get('run'));
			$this->_recordTeamsLast($pay, (string)Context::get('run'));
			$this->add('kind', 'saved');
			$this->add('why', !$file ? '새 자료를 저장했어요.' : ($file->source === 'excel' ? '엑셀 자료를 팀스로 바꿔 저장했어요.' : '팀스 자료를 바꿔 저장했어요.'));
			return;
		}
		$diff = [];
		foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $type)
		{
			$o = $old[$type] ?? ['n' => 0, 'pay' => 0, 'tax' => 0];
			$n = $new[$type] ?? ['n' => 0, 'pay' => 0, 'tax' => 0];
			if ($o !== $n)
			{
				$diff[] = ($labels[$type] ?? $type) . ' · 인원 ' . $o['n'] . '→' . $n['n']
					. ' · 지급액 ' . number_format($o['pay']) . '→' . number_format($n['pay'])
					. ' · 소득세 ' . number_format($o['tax']) . '→' . number_format($n['tax']);
			}
		}
		$analysis['expected_file'] = (int)($file->file_srl ?? 0);
		$analysis['teams_run'] = (string)Context::get('run');
		$analysis['teams_pay'] = $pay;
		$analysis['teams_review'] = true;
		$key = bin2hex(random_bytes(10));
		$pdo->prepare('INSERT OR REPLACE INTO teams_tmp (tkey, member_srl, bizno, attr_ym, company, data, regdate) VALUES (?, ?, ?, ?, ?, ?, ?)')
			->execute([$key, $member, $bizno, $attr, $company, Store::seal(json_encode($analysis, JSON_UNESCAPED_UNICODE)), date('YmdHis')]);
		$this->add('key', $key);
		$this->add('kind', 'ask');
		$this->add('why', implode(' / ', $diff));
	}

	/**
	 * 결과 창에서 체크한 것만 반영 (저장 기록에 '팀스' 한 줄로)
	 */
	public function procMoonsterPayrollTeamsApply()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		if (!Store::ready())
		{
			return new BaseObject(-1, '급여 자료 DB 파일이 연결되지 않았어요.');
		}
		$member = $this->_me();
		$pdo = Store::pdo();
		$done = [];
		$keysSaved = [];
		$runs = [];
		$boards = [];
		$fail = [];
		foreach (array_unique(array_filter(explode(',', preg_replace('/[^0-9a-f,]/', '', (string)Context::get('keys'))))) as $key)
		{
			$st = $pdo->prepare('SELECT * FROM teams_tmp WHERE tkey = ? AND member_srl = ? AND regdate >= ?');
			$st->execute([$key, $member, date('YmdHis', time() - 86400)]);
			$row = $st->fetch();
			if (!$row)
			{
				$fail[] = '시간이 지나 결과가 사라졌어요 · 다시 가져와 주세요';
				continue;
			}
			$analysis = json_decode(Store::open((string)$row->data), true);
			if (!is_array($analysis) || empty($analysis['teams_review']))
			{
				$fail[] = (string)$row->company . ': 결과를 읽지 못했어요';
				continue;
			}
			$reviewPay = (string)($analysis['teams_pay'] ?? '');
			$boards[$reviewPay] ??= Board::list($reviewPay);
			$site = Board::findRow($boards[$reviewPay], (string)$row->bizno);
			if (!$site || !in_array((string)$row->attr_ym, Board::liveAttrs($site), true))
			{
				$fail[] = (string)$row->company . ': 시트 수집 칸이 바뀌었어요. 다시 가져와 주세요.';
				continue;
			}
			try
			{
				$had = Db::getFile((string)$row->bizno, (string)$row->attr_ym) !== null;
				Db::saveFile($member, (string)$row->bizno, (string)$row->attr_ym, (string)$row->company, '팀스 T-7', $analysis, (int)($analysis['expected_file'] ?? 0));
				Db::batchLog('teams', ['bizno' => (string)$row->bizno, 'company' => (string)$row->company, 'attr' => (string)$row->attr_ym, 'how' => $had ? 'replace' : 'new', 'filename' => '팀스 T-7'], (string)($analysis['teams_run'] ?? ''));
				$pdo->prepare('DELETE FROM teams_tmp WHERE tkey = ?')->execute([$key]);
				$done[(string)$row->bizno] = true;
				$keysSaved[] = $key;
				$runs[$analysis['teams_pay']] = $analysis['teams_run'];
			}
			catch (\Exception $e)
			{
				$fail[] = (string)$row->company . ': ' . $e->getMessage();
			}
		}
		foreach ($runs as $pay => $run)
		{
			$this->_recordTeamsLast((string)$pay, (string)$run);
		}
		$this->add('applied', count($done));
		$this->add('saved_keys', $keysSaved);
		$this->add('fail', $fail);
	}

	/** 팀스 가져오기 실행의 사업장 수를 저장 기록에서 집계 */
	protected function _recordTeamsLast(string $pay, string $run): void
	{
		if (!preg_match('/^[a-f0-9]{32}$/D', $run))
		{
			return;
		}
		$log = Db::one("SELECT detail FROM moonster_payroll_log WHERE action = 'save_batch' AND member_srl = ? AND bizno = ? ORDER BY log_srl DESC LIMIT 1", [$this->_me(), $run]);
		$items = json_decode((string)($log->detail ?? ''), true)['items'] ?? [];
		$count = count(array_unique(array_column($items, 'bizno')));
		Store::setSetting('teams_last_' . $pay, json_encode(['at' => date('YmdHis'), 'applied' => $count], JSON_UNESCAPED_UNICODE));
	}

	/** 지급월 범위의 시트 근거가 있는 사업장 × 귀속월 × 소득 */
	protected function _savedRows(string $from, string $to): array
	{
		$pays = [];
		[$y, $m] = [(int)substr($from, 0, 4), (int)substr($from, 4)];
		while (count($pays) < 24)
		{
			$p = sprintf('%04d%02d', $y, $m);
			$pays[] = $p;
			if ($p >= $to)
			{
				break;
			}
			[$y, $m] = Sheet::shiftMonth($y, $m, 1);
		}
		$attrs = [];
		foreach ($pays as $p)
		{
			foreach (Sheet::attrsForPay($p) as $a)
			{
				$attrs[$a] = true;
			}
		}
		$agg = Db::savedAgg(array_keys($attrs));
		$out = [];
		foreach ($pays as $p)
		{
			$board = Board::list($p);
			foreach ($board['rows'] as $row)
			{
				foreach (Board::exportAttrs($row, $p) as $a)
				{
					$f = $agg[$a][$row['bizno']] ?? null;
					if (!$f)
					{
						continue;
					}
					$cell = null;
					foreach ($row['cells'] as $c)
					{
						if ($c['attr'] === $a)
						{
							$cell = $c;
						}
					}
					$types = $f['types'] ?: ['' => ['n' => 0, 'pay' => 0, 'tax' => 0]];
					foreach ($types as $t => $v)
					{
						$out[] = [
							'pay' => $p, 'bizno' => $row['bizno'], 'bizno_fmt' => $row['bizno_fmt'],
							'company' => !empty($row['extra']) ? ($f['company'] ?: $row['company']) : $row['company'],
							'ob' => $row['ob'], 'extra' => !empty($row['extra']),
							'word' => $cell['word'] ?? '', 'status' => $cell['status'] ?? '',
							'attr' => $a, 'type' => (string)$t, 'n' => $v['n'], 'amt' => $v['pay'], 'tax' => $v['tax'],
							'src' => $f['source'], 'at' => $f['regdate'],
						];
					}
				}
			}
		}
		return $out;
	}

	/** 신고월 범위 받기 (YYYY-MM 두 개, 24달까지) */
	protected function _savedRange(): ?array
	{
		$from = self::_ym((string)Context::get('from')) ?? $this->pay;
		$to = self::_ym((string)Context::get('to')) ?? $from;
		if ($to < $from)
		{
			[$from, $to] = [$to, $from];
		}
		return [$from, $to];
	}

	public function procMoonsterPayrollSavedData()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		if (!Store::ready())
		{
			return new BaseObject(-1, '급여 자료 DB 파일이 연결되지 않았어요.');
		}
		[$from, $to] = $this->_savedRange();
		$this->add('from', $from);
		$this->add('to', $to);
		$this->add('rows', $this->_savedRows($from, $to));
	}

	/**
	 * 한 파일로 받기: 고른 조건의 줄을 표 하나로 (지급월·소득·사업자번호·사업장·귀속월·인원·지급액·소득세)
	 */
	public function procMoonsterPayrollSavedExport()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		if (!Store::ready())
		{
			return new BaseObject(-1, '급여 자료 DB 파일이 연결되지 않았어요.');
		}
		[$from, $to] = $this->_savedRange();
		$pick = function ($name) {
			$v = trim((string)Context::get($name));
			return $v === '' ? null : array_flip(explode(',', $v));
		};
		$types = $pick('types');
		$words = $pick('statuses');
		$obs = $pick('obs');
		$rows = [];
		$biz = [];
		$tseen = [];
		foreach ($this->_savedRows($from, $to) as $r)
		{
			if (($types !== null && !isset($types[$r['type']])) || ($words !== null && !isset($words[$r['status'] !== '' ? $r['status'] : '기타'])) || ($obs !== null && !isset($obs[$r['ob'] !== '' ? $r['ob'] : '기타'])))
			{
				continue;
			}
			$biz[$r['bizno']] = true;
			$tseen[$r['type']] = true;
			$rows[] = [(int)substr($r['pay'], 4) . '월', Export::LABELS[$r['type']] ?? '-', $r['bizno'], $r['company'], substr($r['attr'], 0, 4) . '-' . substr($r['attr'], 4), $r['n'], $r['amt'], $r['tax']];
		}
		if (!$rows)
		{
			return new BaseObject(-1, '고른 조건에 맞는 저장 자료가 없어요.');
		}
		$same_year = substr($from, 0, 4) === substr($to, 0, 4);
		$label = $from === $to ? (int)substr($from, 4) . '월' : ($same_year ? (int)substr($from, 4) . '~' . (int)substr($to, 4) . '월' : substr($from, 2, 2) . '년' . (int)substr($from, 4) . '월~' . substr($to, 2, 2) . '년' . (int)substr($to, 4) . '월');
		$tnames = [];
		foreach (Export::LABELS as $k => $v)
		{
			if (isset($tseen[$k]))
			{
				$tnames[] = mb_substr($v, 0, 2);
			}
		}
		$filename = $label . ' 급여자료_' . count($biz) . '곳_' . implode('·', $tnames) . '.xlsx';
		$job = $this->_job();
		$token = bin2hex(random_bytes(12));
		$dest = $job->dir('exports/') . $token . '.xlsx';
		try
		{
			Xlsx::writeSimple($dest, '전체', ['지급월', '소득', '사업자번호', '사업장', '귀속월', '인원', '지급액', '소득세'], $rows, [5, 6, 7]);
		}
		catch (\Exception $e)
		{
			@unlink($dest);
			return new BaseObject(-1, $e->getMessage());
		}
		$_SESSION['moonster_payroll_exports'][$token] = ['path' => $dest, 'filename' => $filename, 'ok' => true, 'checks' => [], 'bizno' => '', 'type' => 'all', 'attrs' => [], 'time' => time()];
		Db::log('saved_export', '', ['from' => $from, 'to' => $to, 'rows' => count($rows), 'biz' => count($biz), 'filename' => $filename]);
		$this->add('filename', $filename);
		$this->add('url', $this->_url(['act' => 'dispMoonsterPayrollDownload', 'token' => $token]));
	}

	/**
	 * 저장 자료 지우기: items = "사업자번호:귀속월,..." (고른 것 / 이 달 전체 / 해지 사업장 모두 화면에서 골라 보냄)
	 */
	public function procMoonsterPayrollSavedDelete()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		if (!Store::ready())
		{
			return new BaseObject(-1, '급여 자료 DB 파일이 연결되지 않았어요.');
		}
		$done = [];
		foreach (array_unique(array_filter(explode(',', (string)Context::get('items')))) as $it)
		{
			[$b, $a] = array_pad(explode(':', $it, 2), 2, '');
			$b = preg_replace('/[^0-9]/', '', $b);
			$a = self::_ym($a) ?? '';
			if (strlen($b) !== 10 || $a === '' || count($done) >= 1000)
			{
				continue;
			}
			$f = Db::getFile($b, $a);
			if ($f)
			{
				Db::deleteFile($b, $a);
				$done[] = ['bizno' => $b, 'company' => (string)$f->company, 'attr' => $a, 'people' => (int)$f->people];
			}
		}
		if ($done)
		{
			Db::log('saved_delete', '', ['why' => mb_substr((string)Context::get('why'), 0, 20), 'items' => $done]);
		}
		$this->add('deleted', count($done));
	}
	public function procMoonsterPayrollSaveConfig()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		if (!$this->_isAdmin())
		{
			return new BaseObject(-1, '관리자만 설정을 바꿀 수 있습니다.');
		}
		$tab = (string)Context::get('tab');
		$this->_go(['view' => 'config', 'tab' => $tab]);
		$config = Config::get();

		if ($tab === 'page')
		{
			$title = trim(strip_tags((string)Context::get('page_title')));
			$title = mb_substr($title !== '' ? $title : lang('moonster_payroll.moonster_payroll_title'), 0, 60);
			if ($title !== (string)$this->module_info->browser_title)
			{
				\Rhymix\Framework\DB::getInstance()->query('UPDATE modules SET browser_title = ? WHERE module_srl = ?', [escape($title, false, true), (int)$this->module_info->module_srl]);
				\Rhymix\Framework\Cache::clearGroup('site_and_module');
			}
			$config->biz_day_prev = max(1, min(31, (int)Context::get('biz_day_prev') ?: 5));
			$config->biz_day_cur = max(1, min(31, (int)Context::get('biz_day_cur') ?: 25));
			$output = Config::save($config);
			if (!$output->toBool())
			{
				return $output;
			}
			$tpl_del = self::_arr(Context::get('tpl_delete'));
			$notes = [];
			foreach (Template::TYPES as $type => $label)
			{
				try
				{
					$f = self::_files('tpl_' . $type)[0] ?? null;
					if ($f)
					{
						Template::save($type, $f);
						$notes[] = Export::LABELS[$type] . ' 양식 바꿈';
					}
					elseif (($tpl_del[$type] ?? '') === 'Y')
					{
						Template::delete($type);
						$notes[] = Export::LABELS[$type] . ' 양식 기본으로';
					}
				}
				catch (\Exception $e)
				{
					$this->_flash('danger', $e->getMessage());
					return;
				}
			}
			$this->_flash('ok', lang('moonster_payroll.moonster_payroll_msg_config_saved') . ($notes ? ' · ' . implode(' · ', $notes) : ''));
			return;
		}
		if ($tab === 'teams')
		{
			try
			{
				Teams::saveSettings((array)Context::getRequestVars());
			}
			catch (\Exception $e)
			{
				$this->_flash('danger', $e->getMessage());
				return;
			}
			$this->_flash('ok', '팀스 연결 설정을 DB 파일에 저장했어요');
			return;
		}
		if ($tab === 'sheet')
		{
			$before = $config->sheet_id . '|' . $config->sheet_tab;
			if ($why = Config::applyForm($config, (array)Context::getRequestVars()))
			{
				$this->_flash('danger', $why);
				return;
			}
			$output = Config::save($config);
			if (!$output->toBool())
			{
				return $output;
			}
			if ($before !== $config->sheet_id . '|' . $config->sheet_tab)
			{
				Sheet::clearCache();
			}
		}
		elseif ($tab === 'access')
		{
			$valid = [];
			foreach (\MemberModel::getGroups() ?: [] as $g)
			{
				if (($g->is_admin ?? 'N') !== 'Y')
				{
					$valid[(int)$g->group_srl] = true;
				}
			}
			$pick = function ($name) use ($valid) {
				$out = [];
				foreach (self::_arr(Context::get($name)) as $g)
				{
					if (isset($valid[(int)$g]))
					{
						$out[] = (int)$g;
					}
				}
				return $out;
			};
			$groups = $pick('manager_groups');
			if (self::managerReason((int)$this->module_info->module_srl, $groups) === '')
			{
				$this->_flash('danger', lang('moonster_payroll.moonster_payroll_msg_lockout'));
				return;
			}
			$config->manager_groups = $groups;
			$config->admin_groups = $pick('admin_groups');
			$config->use_signup = Context::get('use_signup') === 'Y' ? 'Y' : 'N';
			$config->oauth_client_id = trim(preg_replace('/[^0-9A-Za-z\.\-_]/', '', (string)Context::get('oauth_client_id')));
			$secret = trim((string)Context::get('oauth_secret'));
			if ($secret !== '')
			{
				$config->oauth_secret_enc = \Rhymix\Framework\Security::encrypt($secret);
			}
			elseif (Context::get('oauth_secret_remove') === 'Y')
			{
				$config->oauth_secret_enc = '';
			}
			$output = Config::save($config);
			if (!$output->toBool())
			{
				return $output;
			}
		}
		$this->_flash('ok', lang('moonster_payroll.moonster_payroll_msg_config_saved'));
	}

	/**
	 * 보관본 정보 (머리: 업데이트 시각·사람)
	 */
	protected static function _sheetMeta(array $meta, int $fetched): array
	{
		$saved = (int)($meta['saved'] ?? $fetched);
		return [
			'saved' => $saved,
			'saved_at' => $saved ? (date('Ymd', $saved) === date('Ymd') ? date('H:i', $saved) : date('m-d H:i', $saved)) : '',
			'by_member' => (int)($meta['by_member'] ?? 0),
			'by_nick' => (string)($meta['by_nick'] ?? ''),
		];
	}

	/**
	 * conf/info.xml 의 버전 (화면 맨 아래 표시 · app.js 버전과 다르면 경고)
	 */
	protected static function _version(): string
	{
		$xml = @simplexml_load_file(\RX_BASEDIR . 'modules/moonster_payroll/conf/info.xml');
		return $xml ? trim((string)$xml->version) : '';
	}

	protected function _me(): int
	{
		return (int)Context::get('logged_info')->member_srl;
	}

	/**
	 * 새로 읽은 시트 값 (reuse 면 10분 안에 누가 읽어 둔 것 그대로)
	 * @throws \Exception
	 */
	protected function _fresh(Sheet $sheet, object $config, bool $reuse): array
	{
		$p = $sheet->pending();
		if ($reuse && $p && time() - (int)$p['fetched'] < Sheet::PENDING_SECONDS)
		{
			return $p;
		}
		$tok = GAuth::accessToken($config, $this->_me());
		$data = $sheet->withToken($tok['token'])->fetch();
		$sheet->savePending($data, $this->_me());
		return $data;
	}

	/**
	 * 뒤에서 10분마다 (JSON): 보관본 정보 + (구글 연결한 회원만) 시트가 바뀌었는지 숫자만
	 *  - 화면 목록은 안 바꿈. 노란 줄 [바뀜 N곳][요청 N곳], 다른 사람이 업데이트했으면 파란 알약
	 */
	public function procMoonsterPayrollSheetCheck()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$config = Config::get();
		if (!Config::isReady($config))
		{
			$this->add('skip', 'not_ready');
			return;
		}
		$sheet = (new Sheet($config))->forPay($this->pay);
		$cache = $sheet->cache();
		$meta = $cache['meta'] ?? [];
		$this->add('cache', self::_sheetMeta($meta, (int)($cache['fetched'] ?? 0)) + ['hash' => (string)($cache['hash'] ?? ''), 'applied' => $meta['applied'] ?? [], 'pay' => (string)($meta['pay'] ?? '')]);
		if (!Db::rxReady() || !GAuth::get($this->_me()))
		{
			$this->add('skip', 'no_google');
			return;
		}
		if (!$cache)
		{
			$this->add('skip', 'not_loaded');
			return;
		}
		try
		{
			$fresh = $this->_fresh($sheet, $config, true);
			$changes = SheetSync::diff($config, $this->pay, $cache, $fresh);
		}
		catch (\Exception $e)
		{
			$this->add('skip', 'error');
			$this->add('error', $e->getMessage());
			return;
		}
		$this->add('changed', count($changes));
		$this->add('req', count(array_filter($changes, function ($c) { return $c['req']; })));
		$this->add('checked', date('H:i', (int)$fresh['fetched']));
	}

	/**
	 * [시트 업데이트하기] (JSON): 내 구글 계정으로 읽고 바뀐 사업장 목록 + 점검 필요
	 *  - 보관본이 아직 없으면(처음) 바로 보관본으로 저장 (first)
	 *  - reuse=Y (노란 줄 숫자를 눌렀을 때): 10분 안에 읽어 둔 값을 그대로 씀
	 */
	public function procMoonsterPayrollSheetDiff()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$config = Config::get();
		if (!Config::isReady($config))
		{
			return new BaseObject(-1, '설정 › 구글 시트에서 시트 주소를 먼저 넣어 주세요.');
		}
		if (!Db::rxReady() || !GAuth::get($this->_me()))
		{
			$this->add('need_google', true);
			$this->add('oauth_ready', GAuth::ready($config));
			return;
		}
		$sheet = (new Sheet($config))->forPay($this->pay);
		try
		{
			$fresh = $this->_fresh($sheet, $config, Context::get('reuse') === 'Y');
			$cache = $sheet->cache();
			if (!$cache)
			{
				$r = Board::list($this->pay, $fresh);
				if ($r['error'] !== '')
				{
					throw new \Exception($r['error']);
				}
				$sheet->saveCache($fresh['values'], (int)$fresh['fetched'], ['by_member' => $this->_me(), 'by_nick' => (string)Context::get('logged_info')->nick_name, 'applied' => [], 'pay' => $this->pay, 'first' => true]);
				$sheet->dropPending();
				Db::log('sheet_update', '', ['pay' => $this->pay, 'tab' => $sheet->tab(), 'first' => true]);
				$this->add('first', true);
				$this->add('rows', count($r['rows']));
				return;
			}
			$changes = SheetSync::diff($config, $this->pay, $cache, $fresh);
			$checks = SheetSync::checks($config, $this->pay, $fresh);
		}
		catch (\Exception $e)
		{
			return new BaseObject(-1, $e->getMessage());
		}
		if (!$changes && $fresh['hash'] !== $cache['hash'])
		{
			// 이 지급월과 상관없는 곳만 바뀜 → 조용히 보관본을 새 값으로 (알릴 사업장 없음)
			$sheet->saveCache($fresh['values'], (int)$fresh['fetched'], ['by_member' => $this->_me(), 'by_nick' => (string)Context::get('logged_info')->nick_name, 'applied' => [], 'pay' => $this->pay]);
			$sheet->dropPending();
		}
		$this->add('changes', array_values($changes));
		$this->add('checks', $checks);
		$this->add('hash', $fresh['hash']);
		$this->add('fetched', date('m-d H:i', (int)$fresh['fetched']));
		$this->add('tab', $sheet->tab());
	}

	/**
	 * 고른 사업장만 보관본에 반영 (JSON, biznos=쉼표, hash=SheetDiff 의 hash)
	 */
	public function procMoonsterPayrollSheetApply()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$config = Config::get();
		$sheet = (new Sheet($config))->forPay($this->pay);
		$fresh = $sheet->pending();
		if (!$fresh || $fresh['hash'] !== (string)Context::get('hash'))
		{
			return new BaseObject(-1, '그사이 시트를 다시 읽었어요. ⟳ 시트 업데이트하기를 다시 눌러 주세요.');
		}
		$cache = $sheet->cache();
		try
		{
			$changes = $cache ? SheetSync::diff($config, $this->pay, $cache, $fresh) : [];
			$want = array_filter(array_map(function ($b) { return preg_replace('/[^0-9]/', '', $b); }, explode(',', (string)Context::get('biznos'))));
			$pick = array_values(array_intersect(array_map('strval', array_keys($changes)), $want));
			if ($cache && !$pick)
			{
				return new BaseObject(-1, '반영할 사업장을 골라 주세요.');
			}
			$keep = array_values(array_diff(array_map('strval', array_keys($changes)), $pick));
			$m = $cache ? SheetSync::merge($config, $this->pay, $cache, $fresh, $keep) : ['values' => $fresh['values'], 'all' => true];
		}
		catch (\Exception $e)
		{
			return new BaseObject(-1, $e->getMessage());
		}
		if ($m['all'])
		{
			$pick = array_map('strval', array_keys($changes));
			$keep = [];
		}
		$applied = [];
		foreach ($pick as $b)
		{
			$applied[] = ['bizno' => $b, 'company' => $changes[$b]['company'], 'items' => array_slice($changes[$b]['items'], 0, 6)];
		}
		$sheet->saveCache($m['values'], (int)$fresh['fetched'], ['by_member' => $this->_me(), 'by_nick' => (string)Context::get('logged_info')->nick_name, 'applied' => array_slice($applied, 0, 200), 'pay' => $this->pay]);
		if (!$keep)
		{
			$sheet->dropPending();
		}
		Db::log('sheet_update', '', ['pay' => $this->pay, 'tab' => $sheet->tab(), 'applied' => $pick, 'left' => count($keep), 'all' => $m['all']]);
		$this->add('applied', count($pick));
		$this->add('left', count($keep));
		$this->add('all', $m['all']);
	}

	/**
	 * 회원별 화면 기억 저장 (JSON, key·value)
	 */
	public function procMoonsterPayrollSavePref()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		if (!Prefs::set($this->_me(), (string)Context::get('key'), (string)Context::get('value')))
		{
			return new BaseObject(-1, '저장하지 못했습니다.');
		}
	}

	/**
	 * 내 정보: 로그인 이메일 / 비밀번호 바꾸기 (둘 다 지금 비밀번호 확인)
	 */
	public function procMoonsterPayrollSaveAccount()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$tab = Context::get('tab') === 'password' ? 'password' : 'email';
		$this->setRedirectUrl(getNotEncodedUrl('', 'mid', $this->module_info->mid, 'view', 'account', 'tab', $tab));
		$member_srl = (int)Context::get('logged_info')->member_srl;
		$me = \MemberModel::getMemberInfoByMemberSrl($member_srl);
		$current = (string)Context::get('current_password');

		if ($tab === 'email')
		{
			$email = strtolower(trim((string)Context::get('email_address')));
			$_SESSION['moonster_payroll_typed_email'] = $email;
			if (!filter_var($email, FILTER_VALIDATE_EMAIL))
			{
				$this->_flash('danger', '이메일 형식이 아닙니다.');
				return;
			}
			if ($email === strtolower((string)$me->email_address))
			{
				$this->_flash('danger', '지금 쓰는 이메일과 같습니다.');
				return;
			}
			if (!\MemberModel::isValidPassword($me->password, $current, $member_srl))
			{
				$this->_flash('danger', '지금 비밀번호가 맞지 않습니다.');
				return;
			}
			if (\MemberModel::isDeniedEmailHost($email))
			{
				$this->_flash('danger', '이 사이트에서 쓸 수 없는 이메일 주소입니다.');
				return;
			}
			$other = \MemberModel::getMemberSrlByEmailAddress($email);
			if ($other && (int)$other !== $member_srl)
			{
				$this->_flash('danger', '이미 다른 계정이 쓰는 이메일입니다.');
				return;
			}
			$args = new \stdClass;
			$args->member_srl = $member_srl;
			$args->email_address = $email;
			list($args->email_id, $args->email_host) = explode('@', $email, 2);
			$output = executeQuery('member.updateMemberEmailAddress', $args);
			if (!$output->toBool())
			{
				return $output;
			}
			\Member::insertAuthLog($member_srl, 'email_change', (object)['email_address' => $email, 'type' => 'moonster_payroll']);
			\MemberController::clearMemberCache($member_srl);
			$trigger = (object)['member_srl' => $member_srl, 'email_address' => $email];
			\ModuleHandler::triggerCall('member.updateMemberEmailAddress', 'after', $trigger);
			$_SESSION['RHYMIX']['next_refresh'] = true;
			unset($_SESSION['moonster_payroll_typed_email']);
			$this->_flash('ok', '로그인 이메일을 바꿨습니다: ' . $email . ' · 다음 로그인부터 새 이메일로');
			return;
		}

		$new = (string)Context::get('password1');
		if ($new === '' || $new !== (string)Context::get('password2'))
		{
			$this->_flash('danger', '새 비밀번호 두 칸이 서로 다릅니다.');
			return;
		}
		if (!\MemberModel::isValidPassword($me->password, $current, $member_srl))
		{
			$this->_flash('danger', '지금 비밀번호가 맞지 않습니다.');
			return;
		}
		if ($new === $current)
		{
			$this->_flash('danger', '새 비밀번호가 지금 비밀번호와 같습니다.');
			return;
		}
		$args = new \stdClass;
		$args->member_srl = $member_srl;
		$args->password = $new;
		$output = getController('member')->updateMemberPassword($args);
		if (!$output->toBool())
		{
			$this->_flash('danger', $output->getMessage());
			return;
		}
		$member_config = \MemberModel::getMemberConfig();
		if (($member_config->password_change_invalidate_other_sessions ?? 'N') === 'Y')
		{
			\Rhymix\Framework\Session::destroyOtherSessions($member_srl);
		}
		\Member::insertAuthLog($member_srl, 'password_change', (object)['type' => 'moonster_payroll']);
		\MemberController::clearMemberCache($member_srl);
		$_SESSION['RHYMIX']['next_refresh'] = true;
		$this->_flash('ok', '비밀번호를 바꿨습니다.');
	}
}
