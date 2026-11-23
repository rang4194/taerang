<?php

namespace Rhymix\Modules\Moonster_Payroll\Controllers;

use BaseObject;
use Context;
use Rhymix\Modules\Moonster_Payroll\Models\Analyzer;
use Rhymix\Modules\Moonster_Payroll\Models\Config;
use Rhymix\Modules\Moonster_Payroll\Models\Job;
use Rhymix\Modules\Moonster_Payroll\Models\Sheet;
use Rhymix\Modules\Moonster_Payroll\Models\Xlsx;

/**
 * 급여 엑셀 변환 화면
 *
 * 1 대상 목록: 신고월을 고르면 구글 시트에서 신고 대상 사업장(두 블록)을 읽고, 블록마다 업로드 여부·요약을 보여 줌.
 *              줄에서 바로 올리거나, 귀속월을 고르고 여러 개를 한꺼번에 올림 (파일명 사업자번호로 짝지음)
 * 2 점검 → 3 사원매칭 → 4 변환
 * 작업은 회원 × 신고월 단위로 따로 보관한다 (models/Job.php).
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


	/** @var string 신고월 YYYYMM */
	protected $ym = '';

	/**
	 * 권한 확인 + 신고월 정하기 + 오래된 작업 지우기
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
		$ym = self::_ym((string)Context::get('ym'));
		if (!$ym)
		{
			$ym = self::_ym((string)($_SESSION['moonster_payroll_ym'] ?? '')) ?: date('Ym');
		}
		$this->ym = $ym;
		$_SESSION['moonster_payroll_ym'] = $ym;
		Job::cleanup();
		return null;
	}

	protected function _job(): Job
	{
		return Job::load((int)Context::get('logged_info')->member_srl, $this->ym);
	}

	protected function _flash(string $type, string $text, array $details = []): void
	{
		$_SESSION['moonster_payroll_flash'] = ['type' => $type, 'text' => $text, 'details' => array_slice($details, 0, 50)];
	}

	protected function _go(int $step, string $anchor = '', string $biz = '', string $part = ''): void
	{
		$args = ['', 'mid', $this->module_info->mid, 'ym', substr($this->ym, 0, 4) . '-' . substr($this->ym, 4), 'step', $step];
		if ($part !== '')
		{
			array_push($args, 'part', $part);
		}
		if ($biz !== '')
		{
			array_push($args, 'biz', $biz);
		}
		$this->setRedirectUrl(getNotEncodedUrl(...$args) . ($anchor !== '' ? '#' . $anchor : ''));
	}

	/**
	 * 상세 화면 자료: DB 에 저장된 값으로 소득유형별 사람 표
	 */
	protected function _detail(Job $job, string $key): ?array
	{
		$b = $job->state['businesses'][$key] ?? null;
		if (!$b)
		{
			return null;
		}
		try
		{
			$analysis = $job->analysisFor($key);
			if ($analysis === null)
			{
				throw new \Exception('저장된 자료를 찾지 못했습니다.');
			}
		}
		catch (\Exception $e)
		{
			$analysis = $b['analysis'];
			$analysis['warnings'][] = ['level' => 'danger', 'text' => '원본을 다시 읽지 못했습니다: ' . $e->getMessage()];
		}
		$tabs = [];
		$first = '';
		foreach ($analysis['tabs'] as $k => $t)
		{
			$t['flag_count'] = 0;
			foreach ($t['people'] as &$p)
			{
				// 예전에 저장된 '사원코드 빈칸' 표시는 뺌 (사원매칭 기능 삭제)
				$p['flags'] = array_values(array_filter($p['flags'], function ($f) { return $f['level'] !== 'code'; }));
				$t['flag_count'] += $p['flags'] ? 1 : 0;
			}
			unset($p);
			// 사람별로 옮겨 보이는 모음 경고는 빼고, 표 전체에 대한 것만 위에 둠
			$t['tab_warnings'] = array_values(array_filter($t['warnings'], function ($w) { return ($w['scope'] ?? '') !== 'people' && $w['level'] !== 'code'; }));
			if ($first === '' && $t['count'] > 0)
			{
				$first = $k;
			}
			$tabs[$k] = $t;
		}
		return [
			'key' => $key,
			'b' => $b,
			'tabs' => $tabs,
			'first' => $first ?: 'wage',
			'warnings' => $analysis['warnings'],
			'summary' => Job::summary($b),
		];
	}

	protected static function _ym(string $value): ?string
	{
		return preg_match('/^(20[0-9]{2})-?(0[1-9]|1[0-2])$/', trim($value), $m) ? $m[1] . $m[2] : null;
	}

	/**
	 * 시트 대상 목록 (설정이 없거나 실패하면 오류 글자와 함께 빈 목록)
	 */
	protected function _targets(bool $refresh = false, bool $allow_stale = false): array
	{
		$config = Config::get();
		if (!Config::isReady($config))
		{
			return ['rows' => [], 'blocks' => [], 'fetched' => 0, 'total' => 0, 'error' => 'not_ready'];
		}
		try
		{
			return (new Sheet($config))->reportTargets($this->ym, $refresh, $allow_stale) + ['error' => ''];
		}
		catch (\Exception $e)
		{
			return ['rows' => [], 'blocks' => [], 'fetched' => 0, 'total' => 0, 'error' => $e->getMessage()];
		}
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
		$job = $this->_job();
		if ($this->_sync($job))
		{
			$job->save();
		}
		// 화면은 1번(사업장 현황·업로드)만. 예전 step=2/3/4 주소도 여기로
		$step = 1;

		$state = $job->state;
		$businesses = $state['businesses'];
		$blocks = Sheet::blocksFor($this->ym);

		// 설정 (모듈관리자: 기본·구글 시트·권한)
		$settings = null;
		if (Context::get('view') === 'config')
		{
			$config = Config::get();
			$tab = (string)Context::get('tab');
			if (!in_array($tab, ['page', 'sheet', 'access'], true))
			{
				$tab = 'page';
			}
			$check = null;
			if ($tab === 'sheet' && Config::isReady($config))
			{
				try
				{
					$r = (new Sheet($config))->reportTargets($this->ym, Context::get('refresh') === 'Y');
					$check = ['ok' => true, 'text' => (int)substr($this->ym, 4) . '월 신고 대상 ' . count($r['rows']) . '곳 (사업자번호 있는 행 ' . $r['total'] . '개) · 읽은 시각 ' . date('m-d H:i', $r['fetched'])];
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
					// 관리 그룹은 원래 최고관리자라 고를 필요 없음 → 목록에서 뺌
					if (($g->is_admin ?? 'N') === 'Y')
					{
						continue;
					}
					$groups[] = ['srl' => (int)$g->group_srl, 'title' => Context::replaceUserLang((string)$g->title), 'admin' => ($g->is_admin ?? 'N') === 'Y', 'on' => in_array((int)$g->group_srl, $config->manager_groups, true)];
				}
			}
			$settings = [
				'tab' => $tab,
				'sheet_id' => $config->sheet_id,
				'sheet_tab' => $config->sheet_tab,
				'key_in_db' => $config->key_enc !== '',
				'key_email' => $config->key_email,
				'key_saved' => $config->key_saved,
				'key_path_used' => $config->key_enc === '' && $config->key_path !== '',
				'check' => $check,
				'groups' => $groups,
				'use_signup' => $config->use_signup,
				'templates' => \Rhymix\Modules\Moonster_Payroll\Models\Template::all(),
				'site_join' => (\MemberModel::getMemberConfig()->enable_join ?? 'N') === 'Y',
			];
			$step = 0;
		}

		// 내 정보 (로그인 이메일·비밀번호 바꾸기)
		$account = null;
		if (Context::get('view') === 'account')
		{
			$tab = Context::get('tab') === 'password' ? 'password' : 'email';
			$member_config = \MemberModel::getMemberConfig();
			$strength = (string)($member_config->password_strength ?: 'normal');
			Context::loadLang(\RX_BASEDIR . 'modules/member/lang');
			$rules = lang('about_password_strength');
			$me = \MemberModel::getMemberInfoByMemberSrl((int)$logged_info->member_srl);
			$account = [
				'tab' => $tab,
				'email' => (string)($me->email_address ?? ''),
				'user_id' => (string)($me->user_id ?? ''),
				'email_login' => in_array('email_address', (array)($member_config->identifiers ?? ['user_id', 'email_address']), true),
				'rule' => (is_array($rules) || $rules instanceof \ArrayAccess) ? (string)($rules[$strength] ?? '') : '',
				'others_out' => ($member_config->password_change_invalidate_other_sessions ?? 'N') === 'Y',
				'typed' => (string)($_SESSION['moonster_payroll_typed_email'] ?? ''),
			];
			unset($_SESSION['moonster_payroll_typed_email']);
			$step = 0;
		}

		// 사업장 상세 (카드를 눌렀을 때)
		$detail = null;
		$biz = (string)Context::get('biz');
		if ($biz !== '' && isset($businesses[$biz]))
		{
			$detail = $this->_detail($job, $biz);
			$step = 0;
		}

		// 1단계: 시트 대상 + 올린 파일 짝짓기 (사업장당 파일 1개, 블록은 신고 근거로만 보여 줌)
		$targets = ['rows' => [], 'error' => '', 'fetched' => 0, 'total' => 0];
		$list = [];
		$counts = ['targets' => 0, 'need' => 0, 'uploaded' => 0, 'missing' => 0, 'check' => 0, 'special' => 0, 'extra' => 0];
		$pending = [];
		if ($step === 1)
		{
			// 10분 넘은 보관본도 먼저 보여 주고(화면 바로), 새로 읽기는 화면 JS 가 뒤에서 (procMoonsterPayrollSheetRefresh)
			$targets = $this->_targets(Context::get('refresh') === 'Y', true);
			$seen = [];
			foreach ($targets['rows'] as $row)
			{
				// 사업장 줄 ↔ 올린 파일: 이 줄의 귀속월(블록) 순서대로 첫 파일 (옛 작업은 사업자번호 키)
				$key = Job::key($row['bizno']);
				$row['business'] = $businesses[$key] ?? null;
				$seen[$key] = true;
				foreach (array_unique(array_column($row['blocks'], 'attr')) as $attr)
				{
					$k = Job::key($row['bizno'], $attr);
					$seen[$k] = true;
					if (!$row['business'] && isset($businesses[$k]))
					{
						$key = $k;
						$row['business'] = $businesses[$k];
					}
				}
				$row['key'] = $key;
				$row['summary'] = $row['business'] ? Job::summary($row['business']) : null;
				$row['all_special'] = !array_filter($row['blocks'], function ($blk) { return !$blk['special']; });
				$row['status'] = self::_rowStatus($row);
				$counts['need'] += $row['all_special'] ? 0 : 1;
				$counts['uploaded'] += $row['business'] ? 1 : 0;
				$counts['missing'] += (!$row['business'] && !$row['all_special']) ? 1 : 0;
				$counts['check'] += $row['status'] === 'check' ? 1 : 0;
				$counts['special'] += $row['special'] ? 1 : 0;
				$list[] = $row;
			}
			$counts['targets'] = count($list);

			// 시트 목록에 없는 업로드 파일도 아래에 보여 줌
			foreach ($businesses as $key => $b)
			{
				if (isset($seen[$key]))
				{
					continue;
				}
				$counts['extra']++;
				$row = ['bizno' => $b['bizno'], 'company' => $b['company'], 'ceo' => '', 'state' => '', 'special' => false, 'extra' => true,
					'blocks' => [], 'key' => $key, 'business' => $b, 'summary' => Job::summary($b), 'all_special' => false];
				$row['status'] = 'extra';
				$list[] = $row;
			}

			// 한꺼번에 올린 뒤 사업장 고르기를 기다리는 파일
			$by_bizno = [];
			foreach ($targets['rows'] as $row)
			{
				$by_bizno[$row['bizno']] = $row;
			}
			foreach ($state['pending'] as $n => $pf)
			{
				$t = $by_bizno[$pf['guess']] ?? null;
				$pf['n'] = $n;
				$pf['value'] = $pf['guess'] !== '' ? Analyzer::formatBizno($pf['guess']) . ' ' . ($t['company'] ?? $pf['company'] ?? '') : '';
				$pf['in_sheet'] = $t !== null;
				$pf['replace'] = $pf['guess'] !== '' && isset($businesses[Job::key($pf['guess'], (string)($pf['attr'] ?? ''))]);
				$pending[] = $pf;
			}
		}

		Context::set('detail', $detail);
		Context::set('pending', $pending);
		Context::set('settings', $settings);
		$reason = self::managerReason((int)$this->module_info->module_srl);
		Context::set('mp_role', strncmp($reason, 'group:', 6) === 0 ? '모듈관리자 · ' . substr($reason, 6) : '모듈관리자');
		Context::set('mp_logout', getUrl('', 'mid', $this->module_info->mid, 'act', 'dispMemberLogout'));
		Context::set('account', $account);
		Context::set('step', $step);
		Context::set('ym', substr($this->ym, 0, 4) . '-' . substr($this->ym, 4));
		Context::set('ym_raw', $this->ym);
		Context::set('blocks', $blocks);
		Context::set('targets', $targets);
		Context::set('target_list', $list);
		Context::set('counts', $counts);
		Context::set('job_exists', $job->exists());
		Context::set('businesses', $businesses);
		Context::set('is_admin', (Context::get('logged_info')->is_admin ?? 'N') === 'Y');
		Context::set('flash', $_SESSION['moonster_payroll_flash'] ?? null);
		unset($_SESSION['moonster_payroll_flash']);

		$this->_pageClass();
		// 개인 급여 화면이라 브라우저·프록시 캐시 금지
		header('Cache-Control: no-store, private');

		$this->setTemplatePath($this->getSkinPath());
		$this->setTemplateFile('index');
	}

	/**
	 * 레이아웃 없이 모듈만 쓰는 페이지면 body 에 mp-page (바탕색·여백을 스킨이 맡음)
	 */
	protected function _pageClass(): void
	{
		// 제목: 모듈 설정의 브라우저 제목(비었으면 기본 '급여 엑셀 변환') → 화면 머리·로그인·브라우저 탭에 같이 씀
		$title = trim(Context::replaceUserLang((string)($this->module_info->browser_title ?? '')));
		if ($title === '')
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
	 * 줄 상태: done(올림·이상 없음) / check(올림·확인 필요) / todo(미업로드) / special(해지 등만) / extra
	 */
	protected static function _rowStatus(array $row): string
	{
		if (!$row['business'])
		{
			return $row['all_special'] ? 'special' : 'todo';
		}
		$s = $row['summary'];
		return ($s['danger'] + $s['warn']) > 0 ? 'check' : 'done';
	}

	/**
	 * 파일명으로 사업장 짐작: 사업자번호 10자리 → 시트 업체명이 파일명에 들어 있는지
	 * @return array ['bizno' => '', 'how' => 'no|name|', 'company' => 파일명에서 읽은 업체명]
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

	/**
	 * 사업장에 파일 넣기 (줄 올리기·고르기 공통)
	 */
	protected function _put(Job $job, string $tmp, string $name, string $bizno, string $company, array $targets, string $attr = ''): string
	{
		$target = $targets[$bizno] ?? null;
		$blocks = Sheet::blocksFor($this->ym);
		// 귀속월: 올릴 때 고른 값 (파일 안·파일명에 월이 없어 사람이 정함), 안 고르면 시트 블록의 첫 귀속월
		if ($attr === '')
		{
			$attrs = $target ? array_column($target['blocks'], 'attr') : [];
			$attr = (string)($attrs[0] ?? $blocks[0]['attr']);
		}
		if ($target && $target['company'] !== '')
		{
			$company = $target['company'];
		}
		$company = $company !== '' ? $company : Analyzer::formatBizno($bizno);
		$job->storePut($tmp, $name, $bizno, $company, $attr);
		return $attr;
	}

	/**
	 * 귀속월 보관함 → 이 신고월 작업으로 가져오기
	 *  - 이 신고월의 귀속월(시트 블록)들만 가져옴. 보관함에서 바뀐 파일은 다시 분석
	 *  - 보관함에서 빠졌거나 다른 귀속월로 옮긴 파일은 작업에서도 뺌
	 */
	protected function _sync(Job $job, ?array $target_map = null): bool
	{
		$blocks = Sheet::blocksFor($this->ym);
		$attrs = array_values(array_unique(array_column($blocks, 'attr')));
		$changed = false;
		$keep = [];
		foreach ($attrs as $attr)
		{
			foreach ($job->storeIndex($attr) as $bizno => $meta)
			{
				$bizno = (string)$bizno;
				$key = Job::key($bizno, $attr);
				$keep[$key] = true;
				$cur = $job->state['businesses'][$key] ?? null;
				if ($cur && (int)($cur['uploaded'] ?? 0) >= (int)($meta['uploaded'] ?? 0))
				{
					continue;
				}
				$in_sheet = $target_map !== null ? isset($target_map[$bizno]) : (bool)($cur['in_sheet'] ?? true);
				$job->linkBusiness($bizno, $attr, $meta, $blocks[0]['pay'], $in_sheet);
				$changed = true;
			}
		}
		foreach ($job->state['businesses'] as $key => $b)
		{
			if (!empty($b['store_attr']) && !isset($keep[$key]))
			{
				unset($job->state['businesses'][$key]);
				$changed = true;
			}
		}
		return $changed;
	}

	protected function _targetMap(): array
	{
		$map = [];
		foreach ($this->_targets()['rows'] as $row)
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
			return [$f];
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
	 * 업로드
	 *  - 줄에서: target_bizno + 파일 1개 → 바로 그 사업장 (파일명이 달라도 됨)
	 *  - 한꺼번에: 여러 파일 → pending 에 두고 파일마다 사업장을 고르게 함 (파일명으로 미리 짐작)
	 */
	public function procMoonsterPayrollUpload()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$files = self::_files('payroll_files');
		// 한꺼번에 올리기(2번 탭)에서 온 요청이면 처리 뒤에도 2번 탭에 머묾
		$back_part = Context::get('target_bizno') ? '' : 'upload';
		if (!$files)
		{
			$this->_flash('danger', lang('moonster_payroll.moonster_payroll_msg_file_required'));
			return $this->_go(1, '', '', $back_part);
		}
		if (count($files) > Job::MAX_FILES)
		{
			$this->_flash('danger', sprintf(lang('moonster_payroll.moonster_payroll_msg_too_many'), Job::MAX_FILES));
			return $this->_go(1, '', '', $back_part);
		}
		$targets = $this->_targetMap();
		$job = $this->_job();
		$target_bizno = preg_replace('/[^0-9]/', '', (string)Context::get('target_bizno'));
		$attr = self::_ym((string)Context::get('attr_ym')) ?? '';

		// 줄에서 올리기
		if ($target_bizno !== '')
		{
			$f = $files[0];
			$name = basename((string)$f['name']);
			if ($why = Job::checkUpload($f))
			{
				$this->_flash('danger', $name . ' : ' . $why);
				return $this->_go(1, 'biz-' . $target_bizno);
			}
			try
			{
				$attr = $this->_put($job, $f['tmp_name'], $name, $target_bizno, '', $targets, $attr);
				$this->_sync($job, $targets);
				$job->save();
				if (!in_array($attr, array_column(Sheet::blocksFor($this->ym), 'attr'), true))
				{
					$this->_flash('warn', $name . ' : 귀속 ' . substr($attr, 0, 4) . '-' . substr($attr, 4) . ' 보관함에 넣었습니다. 이 신고월 목록에는 나오지 않습니다.');
					return $this->_go(1);
				}
				$this->_flash('ok', sprintf(lang('moonster_payroll.moonster_payroll_msg_uploaded'), $name, $targets[$target_bizno]['company'] ?? Analyzer::formatBizno($target_bizno)));
			}
			catch (\Exception $e)
			{
				$this->_flash('danger', $name . ' : ' . $e->getMessage());
			}
			if (Context::get('back_biz') === 'Y')
			{
				return $this->_go(1, '', Job::key($target_bizno, $attr));
			}
			return $this->_go(1, 'biz-' . $target_bizno);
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
			$job->state['pending'][$n] = ['name' => $name, 'guess' => $g['bizno'], 'how' => $g['how'], 'company' => $g['company'], 'attr' => $attr];
		}
		$job->save();
		if (!$job->state['pending'])
		{
			$this->_flash('danger', lang('moonster_payroll.moonster_payroll_msg_no_valid_file'), $skipped);
			return $this->_go(1, '', '', 'upload');
		}
		$this->_flash($skipped ? 'warn' : 'ok', sprintf(lang('moonster_payroll.moonster_payroll_msg_pending'), count($job->state['pending'])), $skipped);
		return $this->_go(1, '', '', 'upload');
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
			return $this->_go(1, '', '', 'upload');
		}
		$assign = Context::get('assign');
		$assign = is_array($assign) ? $assign : (is_object($assign) ? (array)$assign : []);
		$attr_in = Context::get('attr');
		$attr_in = is_array($attr_in) ? $attr_in : (is_object($attr_in) ? (array)$attr_in : []);
		$targets = $this->_targetMap();
		$ok = 0;
		$notes = [];
		$used = [];
		foreach ($job->state['pending'] as $n => $pf)
		{
			$path = $job->pendingPath((int)$n);
			$digits = preg_replace('/[^0-9]/', '', (string)($assign[$n] ?? ''));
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
			if (isset($used[$bizno]))
			{
				$notes[] = $pf['name'] . ' : ' . $used[$bizno] . ' 과 같은 사업장이라 나중 파일로 바꿈';
			}
			if (!isset($targets[$bizno]))
			{
				$notes[] = $pf['name'] . ' : 시트 신고 대상에 없는 사업장 (목록 아래에 따로 표시)';
			}
			try
			{
				// 입력칸에 '번호 업체명' 으로 들어오면 업체명은 시트 값, 없으면 파일명 값
				$typed = trim(preg_replace('/^[0-9\-\s]+/', '', (string)$assign[$n]));
				$pf_attr = self::_ym((string)($attr_in[$n] ?? '')) ?? (string)($pf['attr'] ?? '');
				$this->_put($job, $path, $pf['name'], $bizno, $typed !== '' ? $typed : (string)$pf['company'], $targets, $pf_attr);
				$used[$bizno] = $pf['name'];
				$ok++;
			}
			catch (\Exception $e)
			{
				$notes[] = $pf['name'] . ' : ' . $e->getMessage();
			}
		}
		$job->clearPending();
		$this->_sync($job, $targets);
		$job->save();
		$this->_flash($notes ? 'warn' : 'ok', sprintf(lang('moonster_payroll.moonster_payroll_msg_assigned'), $ok), $notes);
		return $this->_go(1, '', '', 'upload');
	}

	/**
	 * 페이지 설정 저장 (관리 권한자): 시트 ID·탭·서비스 계정 키(암호화해 DB)
	 */
	public function procMoonsterPayrollSaveConfig()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$tab = (string)Context::get('tab');
		$back = getNotEncodedUrl('', 'mid', $this->module_info->mid, 'view', 'config', 'tab', $tab);
		$this->setRedirectUrl($back);
		$config = Config::get();

		if ($tab === 'page')
		{
			// 페이지 제목 = 이 페이지(mid)의 브라우저 제목. 비우면 기본 제목
			$title = trim(strip_tags((string)Context::get('page_title')));
			$title = mb_substr($title !== '' ? $title : lang('moonster_payroll.moonster_payroll_title'), 0, 60);
			if ($title !== (string)$this->module_info->browser_title)
			{
				\Rhymix\Framework\DB::getInstance()->query('UPDATE modules SET browser_title = ? WHERE module_srl = ?', [escape($title, false, true), (int)$this->module_info->module_srl]);
				\Rhymix\Framework\Cache::clearGroup('site_and_module');
			}
			// 변환 양식 원본 (소득구분별 xlsx 1개): 새 파일이면 바꾸고, '지우기' 체크면 지움
			$tpl_del = Context::get('tpl_delete');
			$tpl_del = is_array($tpl_del) ? $tpl_del : (is_object($tpl_del) ? (array)$tpl_del : []);
			$tpl_notes = [];
			foreach (\Rhymix\Modules\Moonster_Payroll\Models\Template::TYPES as $type => $label)
			{
				try
				{
					$f = self::_files('tpl_' . $type)[0] ?? null;
					if ($f)
					{
						\Rhymix\Modules\Moonster_Payroll\Models\Template::save($type, $f);
						$tpl_notes[] = $label . ' 양식 올림';
					}
					elseif (($tpl_del[$type] ?? '') === 'Y')
					{
						\Rhymix\Modules\Moonster_Payroll\Models\Template::delete($type);
						$tpl_notes[] = $label . ' 양식 지움';
					}
				}
				catch (\Exception $e)
				{
					$this->_flash('danger', $e->getMessage());
					return;
				}
			}
			if ($tpl_notes)
			{
				$this->_flash('ok', implode(' · ', $tpl_notes));
			}
		}
		elseif ($tab === 'sheet')
		{
			$in = (array)Context::getRequestVars();
			unset($in['key_path']);
			if ($why = Config::applyForm($config, $in, $_FILES['key_file'] ?? null))
			{
				$this->_flash('danger', $why);
				return;
			}
			$output = Config::save($config);
			if (!$output->toBool())
			{
				return $output;
			}
			foreach (glob(Sheet::cacheDir() . '*.json') ?: [] as $f)
			{
				@unlink($f);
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
			$groups = [];
			foreach ((array)Context::get('manager_groups') as $g)
			{
				if (isset($valid[(int)$g]))
				{
					$groups[] = (int)$g;
				}
			}
			// 저장하는 사람이 스스로 권한을 잃는 설정은 막음
			if (self::managerReason((int)$this->module_info->module_srl, $groups) === '')
			{
				$this->_flash('danger', lang('moonster_payroll.moonster_payroll_msg_lockout'));
				return;
			}
			$config->manager_groups = $groups;
			$config->use_signup = Context::get('use_signup') === 'Y' ? 'Y' : 'N';
			$output = Config::save($config);
			if (!$output->toBool())
			{
				return $output;
			}
		}
		$this->_flash('ok', lang('moonster_payroll.moonster_payroll_msg_config_saved'));
	}

	/**
	 * 목록이 오래된 시트 보관본으로 떴을 때 화면 JS 가 뒤에서 부름: 시트를 새로 읽고 바뀌었는지 알려 줌
	 */
	public function procMoonsterPayrollSheetRefresh()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$config = Config::get();
		if (!Config::isReady($config))
		{
			return new BaseObject(-1, 'not_ready');
		}
		try
		{
			$r = (new Sheet($config))->reportTargets($this->ym, true);
		}
		catch (\Exception $e)
		{
			return new BaseObject(-1, $e->getMessage());
		}
		$this->add('changed', (string)Context::get('hash') !== $r['hash']);
		$this->add('fetched', date('m-d H:i', $r['fetched']));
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

	/**
	 * 올린 파일 1개 빼기
	 */
	public function procMoonsterPayrollRemove()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$job = $this->_job();
		$key = (string)Context::get('key');
		if (isset($job->state['businesses'][$key]))
		{
			$name = $job->state['businesses'][$key]['company'];
			$job->removeBusiness($key);
			$job->save();
			$this->_flash('ok', sprintf(lang('moonster_payroll.moonster_payroll_msg_removed'), $name));
		}
		return $this->_go(1);
	}

	/**
	 * 올린 파일의 귀속월 고치기 (다시 분석)
	 */
	public function procMoonsterPayrollSetAttr()
	{
		if ($error = $this->_guard())
		{
			return $error;
		}
		$job = $this->_job();
		$key = (string)Context::get('key');
		$attr = self::_ym((string)Context::get('attr_ym'));
		$b = $job->state['businesses'][$key] ?? null;
		if (!$b || $attr === null)
		{
			$this->_flash('danger', '귀속월을 바꾸지 못했습니다. 연·월을 다시 골라 주세요.');
			return $this->_go(1);
		}
		$label = substr($attr, 0, 4) . '-' . substr($attr, 4);
		try
		{
			if (empty($b['store_attr']))
			{
				// 옛 작업 파일: 보관함으로 옮김
				$job->storePut($job->srcPath($key), $b['filename'], $b['bizno'], $b['company'], $attr);
				unset($job->state['businesses'][$key]);
			}
			elseif ($b['store_attr'] !== $attr)
			{
				$job->storeMove($b['store_attr'], $attr, $b['bizno']);
			}
			$this->_sync($job);
			$job->save();
			if (in_array($attr, array_column(Sheet::blocksFor($this->ym), 'attr'), true))
			{
				$this->_flash('ok', $b['company'] . ' : 귀속월을 ' . $label . ' 로 바꿨습니다.');
			}
			else
			{
				$this->_flash('warn', $b['company'] . ' : 귀속 ' . $label . ' 보관함으로 옮겼습니다. 이 신고월 목록에서는 빠집니다.');
			}
		}
		catch (\Exception $e)
		{
			$this->_flash('danger', $b['company'] . ' : ' . $e->getMessage());
		}
		return $this->_go(1, 'biz-' . $b['bizno']);
	}
}
