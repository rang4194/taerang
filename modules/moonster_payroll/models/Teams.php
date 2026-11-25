<?php

namespace Rhymix\Modules\Moonster_Payroll\Models;

/**
 * 팀스(택스앤톡) 급여대장 상세 조회 T-7
 *  - 토큰·서버·규칙은 급여 자료 DB 파일(setting 표)에 저장 (코드·GitHub·라이믹스 DB에는 없음)
 *  - 가져와도 바로 바꾸지 않음: 결과 창에서 체크한 것만 반영
 *  - 규칙: 이미 있는 자료와 다를 때 시트 수집 칸 상태별로 check(미리 체크) / ask(체크 안 함, 확인 필요) / skip(가져오지 않음)
 */
class Teams
{
	public const SERVERS = ['prod' => 'https://taxntalk.com/api/v1', 'dev' => ''];
	public const RULES = ['작업 필요' => 'check', '재작업' => 'check', '신고 대기' => 'ask', '완료' => 'ask', '대상 아님' => 'skip', '참고' => 'skip'];
	public const RULE_LABELS = ['check' => '미리 체크해 둠', 'ask' => '체크 안 함 (확인 필요)', 'skip' => '가져오지 않음'];

	public static function token(): string
	{
		return Store::getSetting('teams_token');
	}

	public static function rules(): array
	{
		$saved = json_decode(Store::getSetting('teams_rules'), true) ?: [];
		$out = [];
		foreach (self::RULES as $st => $def)
		{
			$out[$st] = isset($saved[$st]) && isset(self::RULE_LABELS[$saved[$st]]) ? $saved[$st] : $def;
		}
		return $out;
	}

	public static function settings(): array
	{
		$ready = Store::ready();
		$tok = $ready ? self::token() : '';
		return [
			'ready' => $ready,
			'server' => $ready ? (Store::getSetting('teams_server', 'prod') === 'dev' ? 'dev' : 'prod') : 'prod',
			'dev_url' => $ready ? Store::getSetting('teams_dev_url') : '',
			'token_saved' => $tok !== '',
			'token_tail' => $tok !== '' ? substr($tok, -4) : '',
			'rules' => $ready ? self::rules() : self::RULES,
			'rule_labels' => self::RULE_LABELS,
			'last_check' => $ready ? (json_decode(Store::getSetting('teams_last_check'), true) ?: null) : null,
		];
	}

	/**
	 * @throws \Exception
	 */
	public static function saveSettings(array $in): void
	{
		if (!Store::ready())
		{
			throw new \Exception('먼저 설정 › 저장소에서 DB 파일을 연결해 주세요');
		}
		$tok = trim((string)($in['teams_token'] ?? ''));
		if (($in['teams_token_remove'] ?? '') === 'Y')
		{
			Store::setSetting('teams_token', '');
		}
		elseif ($tok !== '')
		{
			if (!preg_match('/^[A-Za-z0-9._~+\/=-]{16,2048}$/', $tok))
			{
				throw new \Exception('토큰 모양이 이상해요. 담당자에게 받은 글자를 앞뒤 빈칸 없이 그대로 붙여 넣어 주세요');
			}
			Store::setSetting('teams_token', $tok);
		}
		Store::setSetting('teams_server', ($in['teams_server'] ?? '') === 'dev' ? 'dev' : 'prod');
		$dev = trim((string)($in['teams_dev_url'] ?? ''));
		if ($dev !== '' && !preg_match('#^https://[a-z0-9.-]+(/[A-Za-z0-9._/-]*)?$#i', $dev))
		{
			throw new \Exception('개발 서버 주소는 https:// 로 시작해야 해요');
		}
		Store::setSetting('teams_dev_url', rtrim($dev, '/'));
		$rules = [];
		$i = 0;
		foreach (self::RULES as $st => $def)
		{
			$v = (string)($in['rule_' . $i++] ?? $def);
			$rules[$st] = isset(self::RULE_LABELS[$v]) ? $v : $def;
		}
		Store::setSetting('teams_rules', json_encode($rules, JSON_UNESCAPED_UNICODE));
	}

	/** 서버 주소 (운영 고정 / 개발은 설정에 넣은 주소) */
	public static function base(): string
	{
		return Store::getSetting('teams_server', 'prod') === 'dev' ? Store::getSetting('teams_dev_url') : self::SERVERS['prod'];
	}

	/** 시트 수집 칸 상태 → 규칙 (분류 안 된 글자는 확인 필요) */
	public static function ruleFor(string $status): string
	{
		$rules = self::rules();
		return $rules[$status] ?? 'ask';
	}

	/**
	 * T-7 부르기 (한 곳씩, IPv4)
	 * @return array ['http' => 상태, 'body' => 풀린 JSON 또는 null, 'request_id' => 요청 번호, 'error' => curl 오류]
	 */
	public static function fetch(string $bizno, string $attr): array
	{
		$tok = self::token();
		$base = self::base();
		if ($tok === '' || $base === '')
		{
			return ['http' => 0, 'body' => null, 'request_id' => '', 'error' => $tok === '' ? 'no_token' : 'no_server'];
		}
		$b = preg_replace('/[^0-9]/', '', $bizno);
		$url = $base . '/companies/' . substr($b, 0, 3) . '-' . substr($b, 3, 2) . '-' . substr($b, 5) . '/payroll/' . substr($attr, 0, 4) . '-' . substr($attr, 4, 2) . '/details';
		if (!function_exists('curl_init'))
		{
			return ['http' => 0, 'body' => null, 'request_id' => '', 'error' => 'PHP curl 이 꺼져 있어요'];
		}
		$rid = '';
		$ch = curl_init($url);
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tok, 'Accept: application/json'],
			CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT => 40,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$rid) {
				if (stripos($line, 'x-request-id:') === 0)
				{
					$rid = trim(substr($line, 13));
				}
				return strlen($line);
			},
		]);
		$raw = curl_exec($ch);
		$err = $raw === false ? curl_error($ch) : '';
		$http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);
		$body = is_string($raw) ? json_decode($raw, true) : null;
		if (is_array($body) && $rid === '')
		{
			$rid = (string)($body['requestId'] ?? $body['meta']['requestId'] ?? $body['error']['requestId'] ?? '');
		}
		return ['http' => $http, 'body' => is_array($body) ? $body : null, 'request_id' => mb_substr($rid, 0, 80), 'error' => $err];
	}

	/** 실패를 사람 말로: [종류(none|err), 이유] */
	public static function why(array $r): array
	{
		$code = (string)($r['body']['error']['code'] ?? '');
		if ($r['error'] === 'no_token')
		{
			return ['err', '팀스 토큰이 없어요 · 설정 › 팀스 연결에서 넣어 주세요'];
		}
		if ($r['error'] === 'no_server')
		{
			return ['err', '개발 서버 주소가 비어 있어요 · 설정 › 팀스 연결'];
		}
		if ($r['http'] === 0)
		{
			return ['err', '팀스에 연결하지 못했어요 (' . mb_substr((string)$r['error'], 0, 60) . ')'];
		}
		if ($r['http'] === 404 && $code === 'PAYROLL_NOT_FOUND')
		{
			return ['none', '팀스에 이 달 신고가 없어요'];
		}
		$map = [
			'PAYROLL_NOT_CLOSED' => '팀스에서 마감 안 됨 (미처리·반려·취소 포함) · 마감 뒤 다시',
			'AMBIGUOUS_RESOURCE' => '팀스에 같은 달 신고·마감 자료가 겹쳐 있어요 · 팀스에서 정리 뒤 다시',
			'REPORT_CHANGED' => '가져오는 중에 팀스 자료가 바뀌었어요 · 다시',
		];
		if (isset($map[$code]))
		{
			return ['err', $map[$code]];
		}
		if ($r['http'] === 401)
		{
			return ['err', '토큰이 맞지 않아요 (T-7 전용 토큰인지, 운영·개발이 맞는지 확인)'];
		}
		if ($r['http'] === 403)
		{
			return ['err', '팀스가 막았어요 (이 서버 IP 등록 또는 사업장 권한 확인)'];
		}
		if ($r['http'] === 429)
		{
			return ['err', '너무 자주 불렀어요 · 잠시 뒤 다시'];
		}
		return ['err', '팀스 오류 ' . $r['http'] . ($code !== '' ? ' ' . $code : '') . ($r['body']['error']['message'] ?? '' ? ' · ' . mb_substr((string)$r['body']['error']['message'], 0, 80) : '')];
	}

	/**
	 * T-7 응답 → 팀스 엑셀(SmartA 양식)과 같은 모양의 xlsx (Analyzer 로 엑셀 업로드와 똑같이 읽음)
	 * @return array [근로 줄 번호 => 주민번호] (근로 탭에는 주민번호 칸이 없어 따로 넘김)
	 * @param array|null $extra [근로 줄 번호 => ['emp_type' => employeeTypeCode, 'tax_free' => [기타수당 이름 => 참/거짓/null]]] (엑셀 칸이 없어 따로 넘김)
	 */
	public static function toBook(array $data, string $dest, ?array &$extra = null): array
	{
		$extra = [];
		$by = ['근로' => [], '사업' => [], '기타' => [], '일용' => []];
		foreach ((array)($data['rows'] ?? []) as $r)
		{
			$t = (string)($r['incomeType'] ?? '');
			if (isset($by[$t]))
			{
				$by[$t][] = $r;
			}
		}
		$n = function ($v) { return $v === null || $v === '' ? '' : (int)$v; };
		$ym = function ($v) { return preg_replace('/[^0-9]/', '', (string)$v); };
		$sheets = [];
		$rrn = [];

		// 근로: 1줄 큰 머리, 2줄 항목, 3줄부터 사람
		$allow = [];
		$dedx = [];
		foreach ($by['근로'] as $r)
		{
			foreach ((array)($r['earnings']['otherAllowances'] ?? []) as $a)
			{
				$k = trim((string)($a['name'] ?? ''));
				if ($k !== '' && !in_array($k, $allow, true))
				{
					$allow[] = $k;
				}
			}
			foreach ((array)($r['deductions']['otherDeductions'] ?? []) as $a)
			{
				$k = trim((string)($a['name'] ?? ''));
				if ($k !== '' && !in_array($k, $dedx, true))
				{
					$dedx[] = $k;
				}
			}
		}
		$pay_heads = array_merge(['기본급', '상여', '식대', '자가운전'], $allow);
		$ded_heads = array_merge(['국민연금', '건강보험', '고용보험', '장기요양보험료', '소득세', '지방소득세'], $dedx);
		$c_pay = 5 + count($pay_heads);
		$c_ded = $c_pay + 1 + count($ded_heads);
		$c_net = $c_ded + 1;
		$g = [1 => [1 => '사원코드', 2 => '사원명', 3 => '부서', 4 => '직급', 5 => '수당', ($c_pay + 1) => '공제', $c_net => '차인지급액'], 2 => []];
		foreach ($pay_heads as $i => $h)
		{
			$g[2][5 + $i] = $h;
		}
		$g[2][$c_pay] = '지급액계';
		foreach ($ded_heads as $i => $h)
		{
			$g[2][$c_pay + 1 + $i] = $h;
		}
		$g[2][$c_ded] = '공제액계';
		$row = 3;
		foreach ($by['근로'] as $r)
		{
			$e = (array)($r['earnings'] ?? []);
			$d = (array)($r['deductions'] ?? []);
			$etc = trim((string)($r['employeeTypeCode'] ?? ''));
			$line = [2 => (string)($r['name'] ?? ''), 4 => Analyzer::EMP_TYPES[$etc] ?? (string)($r['employeeTypeName'] ?? '')];
			$tf = [];
			foreach ((array)($e['otherAllowances'] ?? []) as $a)
			{
				$k = trim((string)($a['name'] ?? ''));
				if ($k !== '')
				{
					$tf[$k] = isset($a['taxFree']) && is_bool($a['taxFree']) ? $a['taxFree'] : null;
				}
			}
			$extra[$row] = ['emp_type' => $etc, 'tax_free' => $tf];
			$vals = ['기본급' => $e['basicSalary'] ?? null, '상여' => $e['bonus'] ?? null, '식대' => $e['meal'] ?? null, '자가운전' => $e['driving'] ?? null];
			foreach ((array)($e['otherAllowances'] ?? []) as $a)
			{
				$k = trim((string)($a['name'] ?? ''));
				if ($k !== '')
				{
					$vals[$k] = (int)($vals[$k] ?? 0) + (int)($a['amount'] ?? 0);
				}
			}
			foreach ($pay_heads as $i => $h)
			{
				$line[5 + $i] = $n($vals[$h] ?? 0);
			}
			$line[$c_pay] = $n($e['total'] ?? $r['grossAmount'] ?? null);
			$dv = ['국민연금' => $d['nationalPension'] ?? null, '건강보험' => $d['healthInsurance'] ?? null, '고용보험' => $d['employmentInsurance'] ?? null, '장기요양보험료' => $d['longTermCareInsurance'] ?? null, '소득세' => $d['incomeTax'] ?? null, '지방소득세' => $d['localIncomeTax'] ?? null];
			foreach ((array)($d['otherDeductions'] ?? []) as $a)
			{
				$k = trim((string)($a['name'] ?? ''));
				if ($k !== '')
				{
					$dv[$k] = (int)($dv[$k] ?? 0) + (int)($a['amount'] ?? 0);
				}
			}
			foreach ($ded_heads as $i => $h)
			{
				$line[$c_pay + 1 + $i] = $n($dv[$h] ?? 0);
			}
			$line[$c_ded] = $n($d['total'] ?? null);
			$line[$c_net] = $n($d['netAmount'] ?? null);
			$g[$row] = $line;
			$rrn[$row] = (string)($r['rrn'] ?? '');
			$row++;
		}
		$sheets['근로소득'] = ['grid' => $g, 'head' => [1, 2]];

		// 사업: 3줄 머리
		$g = [1 => [1 => '사업소득자료입력 (팀스 T-7 에서 가져옴)'], 3 => []];
		foreach (['귀속년월', '지급년월일', '소득자명', '주민등록번호', '기본주소', '상세주소', '소득구분', '영수일자', '지급총액', '세율(%)', '소득세', '지방소득세', '내.외국인구분', '연말정산'] as $i => $h)
		{
			$g[3][2 + $i] = $h;
		}
		$row = 4;
		foreach ($by['사업'] as $r)
		{
			$d = (array)($r['deductions'] ?? []);
			$g[$row++] = [2 => $ym($r['accrualMonth'] ?? ''), 3 => $ym($r['paymentDate'] ?? ''), 4 => (string)($r['name'] ?? ''), 5 => (string)($r['rrn'] ?? ''),
				8 => (string)($r['incomeName'] ?? $r['incomeCode'] ?? ''), 9 => $ym($r['paymentDate'] ?? ''), 10 => $n($r['grossAmount'] ?? null), 11 => $n($r['taxRate'] ?? null),
				12 => $n($d['incomeTax'] ?? null), 13 => $n($d['localIncomeTax'] ?? null)];
		}
		$sheets['사업소득'] = ['grid' => $g, 'head' => [3]];

		// 기타
		$g = [1 => [1 => '기타소득자료입력 (팀스 T-7 에서 가져옴)'], 3 => []];
		foreach (['귀속년월', '지급년월일', '소득자명', '거주', '거주지국', '내/외국인', '기본주소', '상세주소', '주민등록번호', '소득구분', '영수일자', '지급총액', '필요경비', '소득금액', '세율(%)', '소득세', '지방소득세'] as $i => $h)
		{
			$g[3][2 + $i] = $h;
		}
		$row = 4;
		foreach ($by['기타'] as $r)
		{
			$d = (array)($r['deductions'] ?? []);
			$gross = $r['grossAmount'] ?? null;
			$exp = $r['necessaryExpense'] ?? null;
			$g[$row++] = [2 => $ym($r['accrualMonth'] ?? ''), 3 => $ym($r['paymentDate'] ?? ''), 4 => (string)($r['name'] ?? ''), 10 => (string)($r['rrn'] ?? ''),
				11 => (string)($r['incomeCode'] ?? $r['incomeName'] ?? ''), 12 => $ym($r['paymentDate'] ?? ''), 13 => $n($gross), 14 => $n($exp),
				15 => $gross === null ? '' : (int)$gross - (int)$exp, 16 => $n($r['taxRate'] ?? null), 17 => $n($d['incomeTax'] ?? null), 18 => $n($d['localIncomeTax'] ?? null)];
		}
		$sheets['기타소득'] = ['grid' => $g, 'head' => [3]];

		// 일용: 4줄 머리
		$g = [1 => [1 => '일용직급여일괄입력 (팀스 T-7 에서 가져옴)'], 3 => [1 => '일용직 사원정보', 3 => '일용직 급여등록 정보'], 4 => []];
		foreach (['사원명', '주민(외국인)등록번호', '지급월', '귀속월', '근무일수', '최종근무일', '총지급액', '비과세소득', '고용보험', '국민연금', '건강보험', '요양보험', '소득세', '지방소득세'] as $i => $h)
		{
			$g[4][1 + $i] = $h;
		}
		$row = 5;
		foreach ($by['일용'] as $r)
		{
			$d = (array)($r['deductions'] ?? []);
			$acc = $ym($r['accrualMonth'] ?? '');
			$last = $r['lastWorkDay'] ?? null;
			$g[$row++] = [1 => (string)($r['name'] ?? ''), 2 => (string)($r['rrn'] ?? ''), 3 => $ym($r['paymentMonth'] ?? ''), 4 => $acc, 5 => $n($r['workDays'] ?? null),
				6 => $last !== null && $acc !== '' ? $acc . sprintf('%02d', (int)$last) : '', 7 => $n($r['grossAmount'] ?? null), 8 => $n($r['nonTaxableIncome'] ?? null),
				9 => $n($d['employmentInsurance'] ?? null), 10 => $n($d['nationalPension'] ?? null), 11 => $n($d['healthInsurance'] ?? null), 12 => $n($d['longTermCareInsurance'] ?? null),
				13 => $n($d['incomeTax'] ?? null), 14 => $n($d['localIncomeTax'] ?? null)];
		}
		$sheets['일용직(일괄)'] = ['grid' => $g, 'head' => [4]];

		Xlsx::writeBook($dest, $sheets);
		return $rrn;
	}

	/** 소득별 인원·지급액·세금 (같은지 비교용) */
	public static function sums(array $analysis): array
	{
		$out = [];
		foreach ((array)($analysis['tabs'] ?? []) as $k => $t)
		{
			$n = 0; $pay = 0; $tax = 0;
			foreach ((array)($t['people'] ?? []) as $p)
			{
				$n++;
				$pay += (int)($p['pay'] ?? 0);
				$tax += (int)($p['tax'] ?? 0);
			}
			if ($n)
			{
				$out[$k] = ['n' => $n, 'pay' => $pay, 'tax' => $tax];
			}
		}
		ksort($out);
		return $out;
	}
}
