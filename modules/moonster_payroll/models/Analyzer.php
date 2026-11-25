<?php

namespace Rhymix\Modules\Moonster_Payroll\Models;

/**
 * taxntalk 급여 엑셀(사업장 1곳 = 파일 1개) 점검
 *
 * 탭 4개: 근로소득(사원명 기준 요약) / 사업소득·기타소득·일용직(일괄) (SmartA 10 공식 업로드 서식).
 * 열 위치는 고정하지 않고 머리글 이름으로 찾는다 (서식이 바뀌어도 머리글 이름만 같으면 동작).
 */
class Analyzer
{
	/**
	 * 탭 종류 => [화면 이름, 시트 이름 후보, 머리글 기준 글자]
	 */
	public const TABS = [
		'wage' => ['label' => '근로소득', 'names' => ['근로소득'], 'key' => '사원명'],
		'biz' => ['label' => '사업소득', 'names' => ['사업소득'], 'key' => '소득자명'],
		'etc' => ['label' => '기타소득', 'names' => ['기타소득'], 'key' => '소득자명'],
		'daily' => ['label' => '일용소득', 'names' => ['일용직(일괄)', '일용직', '일용'], 'key' => '사원명'],
	];

	/**
	 * 이 글자가 들어간 시트는 소득 탭으로 보지 않음 (팀스 일용 파일의 '근로내용확인신고서' 탭 등)
	 */
	public const SKIP_SHEETS = ['근로내용확인', '신고서'];

	/**
	 * 개인정보 칸 (머리글에 이 글자가 있으면 DB 에 암호화해 저장)
	 */
	public const SECRET_HEADS = ['주민', '주소', '전화', '휴대'];

	public static function isSecretHead(string $head): bool
	{
		foreach (self::SECRET_HEADS as $w)
		{
			if (mb_strpos($head, $w) !== false)
			{
				return true;
			}
		}
		return false;
	}

	/**
	 * 파일명 "사업자번호_업체명.xlsx" => ['bizno' => '7141101569', 'company' => '피자마루 지축점']
	 * 사업자번호는 하이픈 있어도 됨. 브라우저가 붙이는 " (1)" 같은 꼬리는 뺀다.
	 */
	public static function parseFileName(string $filename): ?array
	{
		$base = preg_replace('/\.xlsx$/i', '', trim(basename($filename)));
		$base = preg_replace('/\s*\(\d+\)$/', '', $base);
		if (!preg_match('/^([0-9]{3}-?[0-9]{2}-?[0-9]{5})[_\s]+(.+)$/u', $base, $m))
		{
			return null;
		}
		$company = trim($m[2]);
		if ($company === '')
		{
			return null;
		}
		return ['bizno' => preg_replace('/[^0-9]/', '', $m[1]), 'company' => $company];
	}

	public static function formatBizno(string $bizno): string
	{
		return strlen($bizno) === 10 ? substr($bizno, 0, 3) . '-' . substr($bizno, 3, 2) . '-' . substr($bizno, 5) : $bizno;
	}

	/**
	 * 202610 => 2026년 10월
	 */
	public static function formatYm(string $ym): string
	{
		return strlen($ym) === 6 ? substr($ym, 0, 4) . '년 ' . (int)substr($ym, 4) . '월' : '';
	}

	/**
	 * 이름 비교용 (공백 제거, 소문자)
	 */
	public static function normName(string $name): string
	{
		return mb_strtolower(preg_replace('/[\s\x{3000}·\.]+/u', '', $name));
	}

	/**
	 * 머리글 비교용 (공백·줄바꿈·괄호 안 제거)
	 */
	public static function normHead(string $text): string
	{
		return preg_replace('/\s+/u', '', $text);
	}

	public static function num($value): int
	{
		$s = str_replace([',', ' '], '', (string)$value);
		return is_numeric($s) ? (int)round((float)$s) : 0;
	}

	/** 사원 구분 (팀스 employeeTypeCode 와 같은 숫자) => 엑셀 직급 칸 글자 */
	public const EMP_TYPES = ['1' => '직원', '2' => '임원', '21' => '직원(직계가족)', '22' => '임원(직계가족)', '99' => '대표'];

	/**
	 * 엑셀 직급 글자 → 사원 구분 숫자 (대표 99 / 임원 2 / 직원 1, '직계'가 있으면 22·21, 그 밖·빈칸 '')
	 * 직급 글자 자체는 저장하지 않고 이 숫자만 저장 (11-25)
	 */
	public static function empType(string $rank): string
	{
		$n = self::normHead($rank);
		if ($n === '')
		{
			return '';
		}
		$family = mb_strpos($n, '직계') !== false;
		if (mb_strpos($n, '대표') !== false)
		{
			return '99';
		}
		if (mb_strpos($n, '임원') !== false)
		{
			return $family ? '22' : '2';
		}
		if (mb_strpos($n, '직원') !== false)
		{
			return $family ? '21' : '1';
		}
		return '';
	}

	/**
	 * 주민번호 가리기: 9001011234567 => 900101-1******
	 */
	public static function maskRrn(string $rrn): string
	{
		$d = preg_replace('/[^0-9]/', '', $rrn);
		if (strlen($d) !== 13)
		{
			return $rrn === '' ? '' : '형식 오류';
		}
		return substr($d, 0, 6) . '-' . $d[6] . '******';
	}

	/**
	 * 점검: 파일 1개 → 탭별 인원·합계·경고
	 *
	 * @param string|array $ym_attr 귀속월 YYYYMM (신고 블록이 둘이면 둘 다 — 파일 하나에 두 귀속월이 섞여 있을 수 있음)
	 * @param string $ym_pay 지급월 YYYYMM
	 */
	public static function analyze(string $path, $ym_attr, string $ym_pay, ?array $choice = null): array
	{
		$ym_attr = array_values(array_filter((array)$ym_attr));
		$sheets = Xlsx::read($path);
		$result = ['tabs' => [], 'warnings' => []];
		$picked = self::pickSheets($sheets, $choice);

		foreach (self::TABS as $key => $def)
		{
			$names = $picked[$key] ?? [];
			$tab = self::_blankTab($key);
			$tab['sheet'] = $names ? implode(' + ', $names) : null;
			$tab['present'] = (bool)$names;
			foreach ($names as $i => $sheet_name)
			{
				$one = $i === 0 ? $tab : self::_blankTab($key);
				$rows = $sheets[$sheet_name];
				if ($key === 'wage')
				{
					self::_wage($rows, $one);
				}
				else
				{
					self::_official($key, $rows, $one, $ym_attr, $ym_pay);
				}
				if ($i === 0)
				{
					$tab = $one;
					continue;
				}
				// 같은 소득 탭 둘 이상 합치기 (사용자가 고른 경우)
				$tab['people'] = array_merge($tab['people'], $one['people']);
				$tab['pay'] += $one['pay'];
				$tab['ded'] += $one['ded'];
				$tab['net'] += $one['net'];
				$tab['count'] = count($tab['people']);
				$tab['warnings'] = array_merge($tab['warnings'], $one['warnings']);
			}
			$tab['sheet'] = $names ? implode(' + ', $names) : null;
			$result['tabs'][$key] = $tab;
		}

		if (!$result['tabs']['wage']['present'])
		{
			$result['warnings'][] = ['level' => 'warn', 'text' => '근로소득 탭이 없습니다.'];
		}
		$total = 0;
		foreach ($result['tabs'] as $tab)
		{
			$total += $tab['count'];
		}
		if ($total === 0)
		{
			$result['warnings'][] = ['level' => 'info', 'text' => '모든 탭에 자료가 없습니다.'];
		}
		return $result;
	}

	protected static function _blankTab(string $key): array
	{
		return [
			'key' => $key,
			'label' => self::TABS[$key]['label'],
			'sheet' => null,
			'present' => false,
			'count' => 0,
			'pay' => 0,
			'ded' => 0,
			'net' => 0,
			'people' => [],
			'warnings' => [],
		];
	}

	/**
	 * 머리 줄 글자로 소득 짐작 (탭 이름이 sheet1 등일 때)
	 *  근로 = 사원명 + 지급액계/기본급/차인지급액 · 일용 = 근무일수/최종근무일 + 총지급액
	 *  기타 = 소득자명 + 필요경비 · 사업 = 소득자명 + 지급총액 (필요경비 없음)
	 */
	public static function guessByHead(array $rows): ?string
	{
		$h = [];
		foreach ($rows as $r => $cells)
		{
			if ($r > 15)
			{
				break;
			}
			foreach ($cells as $v)
			{
				$n = self::normHead((string)$v);
				if ($n !== '')
				{
					$h[$n] = true;
				}
			}
		}
		$has = function (array $words) use ($h) {
			foreach ($words as $w)
			{
				if (isset($h[$w]))
				{
					return true;
				}
			}
			return false;
		};
		if ($has(['근무일수', '최종근무일']) && $has(['총지급액']))
		{
			return 'daily';
		}
		if ($has(['소득자명']) && $has(['필요경비']))
		{
			return 'etc';
		}
		if ($has(['소득자명']) && $has(['지급총액']))
		{
			return 'biz';
		}
		if ($has(['사원명']) && $has(['지급액계', '기본급', '차인지급액']))
		{
			return 'wage';
		}
		return null;
	}

	protected static function _isSkipSheet(string $name): bool
	{
		foreach (self::SKIP_SHEETS as $w)
		{
			if (mb_strpos(self::normHead($name), $w) !== false)
			{
				return true;
			}
		}
		return false;
	}

	protected static function _byName(string $name): ?string
	{
		foreach (self::TABS as $key => $def)
		{
			foreach ($def['names'] as $cand)
			{
				if (self::normHead($name) === self::normHead($cand))
				{
					return $key;
				}
			}
		}
		foreach (self::TABS as $key => $def)
		{
			foreach ($def['names'] as $cand)
			{
				if (mb_strpos(self::normHead($name), self::normHead($cand)) !== false)
				{
					return $key;
				}
			}
		}
		return null;
	}

	protected static function _isEmptySheet(array $rows): bool
	{
		foreach ($rows as $cells)
		{
			foreach ($cells as $v)
			{
				if (trim((string)$v) !== '')
				{
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * 탭마다 어떻게 읽을지 (사업장 정하기 줄에 보여 줌)
	 * @return array [['sheet','by'=>'name'|'head'|'','type'=>key|'','skip'=>사유|'','count','pay']]
	 */
	public static function sheetPlan(array $sheets): array
	{
		$plan = [];
		foreach ($sheets as $name => $rows)
		{
			$name = (string)$name;
			$row = ['sheet' => $name, 'by' => '', 'type' => '', 'skip' => '', 'count' => 0, 'pay' => 0];
			if (self::_isSkipSheet($name))
			{
				$row['skip'] = 'report';
			}
			elseif (self::_isEmptySheet((array)$rows))
			{
				$row['skip'] = 'empty';
			}
			elseif (($t = self::_byName($name)) !== null)
			{
				$row['by'] = 'name';
				$row['type'] = $t;
			}
			elseif (($t = self::guessByHead((array)$rows)) !== null)
			{
				$row['by'] = 'head';
				$row['type'] = $t;
			}
			if ($row['type'] !== '')
			{
				$tab = self::_blankTab($row['type']);
				if ($row['type'] === 'wage')
				{
					self::_wage((array)$rows, $tab);
				}
				else
				{
					self::_official($row['type'], (array)$rows, $tab, [], '');
				}
				$row['count'] = (int)$tab['count'];
				$row['pay'] = (int)$tab['pay'];
			}
			$plan[] = $row;
		}
		return $plan;
	}

	/**
	 * 소득별로 읽을 탭 이름
	 *  $choice = null : 자동 (이름이 맞는 탭 → 없으면 머리 줄로 짐작한 탭, 같은 소득이 둘이면 앞 탭만)
	 *  $choice = [탭 이름 => 소득 key 또는 ''] : 사용자가 고른 대로 (같은 소득 여러 탭이면 합침)
	 */
	public static function pickSheets(array $sheets, ?array $choice = null): array
	{
		$picked = [];
		if ($choice !== null)
		{
			foreach ($sheets as $name => $rows)
			{
				$t = (string)($choice[(string)$name] ?? '');
				if ($t !== '' && isset(self::TABS[$t]) && !self::_isSkipSheet((string)$name))
				{
					$picked[$t][] = (string)$name;
				}
			}
			return $picked;
		}
		$plan = [];
		foreach ($sheets as $name => $rows)
		{
			$name = (string)$name;
			if (self::_isSkipSheet($name) || self::_isEmptySheet((array)$rows))
			{
				continue;
			}
			$plan[] = [$name, self::_byName($name), null, (array)$rows];
		}
		foreach (self::TABS as $key => $def)
		{
			// 이름이 정확히 맞는 탭 먼저 (예전 _findSheet 와 같은 순서)
			foreach ($def['names'] as $cand)
			{
				foreach ($plan as $p)
				{
					if (!isset($picked[$key]) && self::normHead($p[0]) === self::normHead($cand))
					{
						$picked[$key] = [$p[0]];
					}
				}
			}
			if (!isset($picked[$key]))
			{
				foreach ($plan as $p)
				{
					if ($p[1] === $key)
					{
						$picked[$key] = [$p[0]];
						break;
					}
				}
			}
		}
		$used = [];
		foreach ($picked as $names)
		{
			$used[$names[0]] = true;
		}
		foreach (self::TABS as $key => $def)
		{
			if (isset($picked[$key]))
			{
				continue;
			}
			foreach ($plan as $p)
			{
				if ($p[1] === null && !isset($used[$p[0]]) && self::guessByHead($p[3]) === $key)
				{
					$picked[$key] = [$p[0]];
					$used[$p[0]] = true;
					break;
				}
			}
		}
		return $picked;
	}

	protected static function _findSheet(array $names, array $candidates): ?string
	{
		$names = array_values(array_filter($names, function ($n) {
			foreach (self::SKIP_SHEETS as $w)
			{
				if (mb_strpos(self::normHead((string)$n), $w) !== false)
				{
					return false;
				}
			}
			return true;
		}));
		foreach ($candidates as $cand)
		{
			foreach ($names as $name)
			{
				if (self::normHead($name) === self::normHead($cand))
				{
					return $name;
				}
			}
		}
		foreach ($candidates as $cand)
		{
			foreach ($names as $name)
			{
				if (mb_strpos(self::normHead($name), self::normHead($cand)) !== false)
				{
					return $name;
				}
			}
		}
		return null;
	}

	/**
	 * 머리글 줄 찾기: 첫 15행 안에서 기준 글자와 같은 칸이 있는 행
	 */
	protected static function _headerRow(array $rows, string $key): int
	{
		foreach ($rows as $r => $cells)
		{
			if ($r > 15)
			{
				break;
			}
			foreach ($cells as $v)
			{
				if (self::normHead($v) === $key)
				{
					return $r;
				}
			}
		}
		return 0;
	}

	/**
	 * 머리글 이름 => 열번호 (여러 줄 머리글이면 아래 줄이 덮어씀, 같은 이름은 처음 것)
	 */
	protected static function _headMap(array $rows, array $header_rows): array
	{
		$map = [];
		foreach ($header_rows as $hr)
		{
			foreach ($rows[$hr] ?? [] as $c => $v)
			{
				$h = self::normHead($v);
				if ($h !== '' && $h !== '-' && !isset($map[$h]))
				{
					$map[$h] = $c;
				}
			}
		}
		return $map;
	}

	protected static function _col(array $map, array $names): int
	{
		foreach ($names as $n)
		{
			if (isset($map[$n]))
			{
				return $map[$n];
			}
		}
		foreach ($names as $n)
		{
			foreach ($map as $h => $c)
			{
				if (mb_strpos($h, $n) === 0)
				{
					return $c;
				}
			}
		}
		return 0;
	}

	protected static function _isTotalRow(array $cells): bool
	{
		foreach ([1, 2, 3, 4] as $c)
		{
			$v = self::normHead($cells[$c] ?? '');
			if (in_array($v, ['합계', '총계', '계', '합 계'], true))
			{
				return true;
			}
		}
		return false;
	}

	/**
	 * 근로소득 (다단 머리글: 사원코드·사원명·부서·직급 / 수당 … 지급액계 / 공제 … 공제액계 / 차인지급액, 마지막 합계 행)
	 */
	protected static function _wage(array $rows, array &$tab): void
	{
		$hr = self::_headerRow($rows, '사원명');
		if (!$hr)
		{
			$tab['warnings'][] = ['level' => 'danger', 'text' => "'사원명' 머리글을 찾지 못했습니다."];
			return;
		}
		$sub = $hr + 1;
		$has_sub = false;
		foreach ($rows[$sub] ?? [] as $v)
		{
			if (in_array(self::normHead($v), ['기본급', '지급액계', '국민연금'], true))
			{
				$has_sub = true;
				break;
			}
		}
		$map = self::_headMap($rows, $has_sub ? [$hr, $sub] : [$hr]);
		$start = $has_sub ? $sub + 1 : $hr + 1;

		$c_code = self::_col($map, ['사원코드', '사번', '코드']);
		$c_name = self::_col($map, ['사원명', '성명']);
		$c_dept = self::_col($map, ['부서']);
		$c_rank = self::_col($map, ['직급', '직위']);
		$c_pay = self::_col($map, ['지급액계', '지급합계', '지급계']);
		$c_ded = self::_col($map, ['공제액계', '공제합계', '공제계']);
		$c_net = self::_col($map, ['차인지급액', '실지급액']);
		$c_np = self::_col($map, ['국민연금']);
		$c_hi = self::_col($map, ['건강보험']);
		$c_ei = self::_col($map, ['고용보험']);
		$c_lt = self::_col($map, ['장기요양보험료', '장기요양']);
		$c_it = self::_col($map, ['소득세']);
		$c_lit = self::_col($map, ['지방소득세']);
		$tab['code_col'] = $c_code;
		$tab['header_row'] = $hr;
		if (!$c_pay || !$c_net)
		{
			$tab['warnings'][] = ['level' => 'danger', 'text' => "'지급액계'·'차인지급액' 열을 찾지 못했습니다."];
		}

		// 수당 칸 = 직급 다음 ~ 지급액계 앞, 공제 칸 = 지급액계 다음 ~ 공제액계 앞
		$first_pay_col = max($c_code, $c_name, $c_dept, $c_rank) + 1;
		$heads = self::_headNames($rows, $has_sub ? [$hr, $sub] : [$hr]);
		$pay_cols = [];
		// 이름 없는 칸('-' 또는 빈 머리글)은 항목으로 보지 않음
		for ($c = $first_pay_col; $c_pay && $c < $c_pay; $c++)
		{
			if (isset($heads[$c]))
			{
				$pay_cols[$c] = $heads[$c];
			}
		}
		$ded_cols = [];
		for ($c = $c_pay + 1; $c_pay && $c_ded && $c < $c_ded; $c++)
		{
			if (isset($heads[$c]))
			{
				$ded_cols[$c] = $heads[$c];
			}
		}
		$cell_cols = self::_cellCols($heads);
		$tab['heads'] = array_values($cell_cols);
		$tab['pay_heads'] = array_values($pay_cols);
		$tab['ded_heads'] = array_values($ded_cols);

		$sum_row = null;
		$total_row = 0;
		$last_r = max(array_keys($rows) ?: [0]);
		for ($r = $start; $r <= $last_r; $r++)
		{
			$cells = $rows[$r] ?? [];
			if (!$cells)
			{
				continue;
			}
			if (self::_isTotalRow($cells))
			{
				$sum_row = $cells;
				$total_row = $r;
				break;
			}
			$name = trim($cells[$c_name] ?? '');
			if ($name === '')
			{
				continue;
			}
			$p = [
				'row' => $r,
				'code' => trim($cells[$c_code] ?? ''),
				'name' => $name,
				'dept' => trim($cells[$c_dept] ?? ''),
				'rank' => trim($cells[$c_rank] ?? ''),
				'emp_type' => self::empType((string)($cells[$c_rank] ?? '')),
				'pay' => self::num($cells[$c_pay] ?? 0),
				'ded' => self::num($cells[$c_ded] ?? 0),
				'net' => self::num($cells[$c_net] ?? 0),
				'ins' => [
					'국민연금' => self::num($cells[$c_np] ?? 0),
					'건강보험' => self::num($cells[$c_hi] ?? 0),
					'고용보험' => self::num($cells[$c_ei] ?? 0),
					'장기요양' => self::num($cells[$c_lt] ?? 0),
				],
				'tax' => self::num($cells[$c_it] ?? 0) + self::num($cells[$c_lit] ?? 0),
				'pay_items' => self::_items($cells, $pay_cols),
				'ded_items' => self::_items($cells, $ded_cols),
				'cells' => self::_cells($cells, $cell_cols),
				'flags' => [],
			];

			// 칸 합 점검
			if ($c_pay > $first_pay_col)
			{
				$s = 0;
				for ($c = $first_pay_col; $c < $c_pay; $c++)
				{
					$s += self::num($cells[$c] ?? 0);
				}
				if ($s !== $p['pay'])
				{
					$p['flags'][] = ['level' => 'warn', 'text' => '수당 합 ' . number_format($s) . ' ≠ 지급액계'];
				}
			}
			if ($c_ded > $c_pay + 1)
			{
				$s = 0;
				for ($c = $c_pay + 1; $c < $c_ded; $c++)
				{
					$s += self::num($cells[$c] ?? 0);
				}
				if ($s !== $p['ded'])
				{
					$p['flags'][] = ['level' => 'warn', 'text' => '공제 합 ' . number_format($s) . ' ≠ 공제액계'];
				}
			}
			if ($p['pay'] - $p['ded'] !== $p['net'])
			{
				$p['flags'][] = ['level' => 'warn', 'text' => '지급−공제 ≠ 차인지급액'];
			}

			// 4대보험: 급여가 있는데 전부 0 / 일부만
			$ins_nonzero = array_filter($p['ins']);
			$is_ceo = $p['emp_type'] === '99';
			if ($p['pay'] > 0 && !$ins_nonzero)
			{
				$p['flags'][] = ['level' => 'info', 'text' => '4대보험 0원'];
			}
			elseif ($ins_nonzero && count($ins_nonzero) < 4)
			{
				$zero = array_keys(array_diff_key($p['ins'], $ins_nonzero));
				$p['flags'][] = ['level' => 'warn', 'text' => '4대보험 일부만 (' . implode('·', $zero) . ' 0원)'];
			}
			if ($is_ceo && $p['pay'] === 0)
			{
				$p['flags'][] = ['level' => 'info', 'text' => '대표 0원'];
			}
			elseif ($p['pay'] === 0)
			{
				$p['flags'][] = ['level' => 'info', 'text' => '지급 0원'];
			}

			$tab['people'][] = $p;
			$tab['pay'] += $p['pay'];
			$tab['ded'] += $p['ded'];
			$tab['net'] += $p['net'];
		}
		$tab['count'] = count($tab['people']);
		$tab['total_row'] = $total_row;
		$tab['total_is_last'] = $total_row > 0 && $total_row === $last_r;

		if ($sum_row !== null)
		{
			$checks = ['지급액계' => [$c_pay, $tab['pay']], '공제액계' => [$c_ded, $tab['ded']], '차인지급액' => [$c_net, $tab['net']]];
			foreach ($checks as $label => [$c, $mine])
			{
				if ($c && self::num($sum_row[$c] ?? 0) !== $mine)
				{
					$tab['warnings'][] = ['level' => 'warn', 'text' => "합계 행 {$label} " . number_format(self::num($sum_row[$c] ?? 0)) . ' ≠ 사원 합 ' . number_format($mine)];
				}
			}
		}

		// 사람별 확인 항목을 탭 경고로 모아 보여 줌 (4대보험 0원·일부만, 대표 0원, 칸 합 불일치)
		$groups = [];
		foreach ($tab['people'] as $p)
		{
			foreach ($p['flags'] as $f)
			{
				if ($f['level'] === 'code')
				{
					continue;
				}
				$label = preg_replace('/\s*\(.*$/u', '', $f['text']);
				$label = preg_replace('/^(수당 합|공제 합) .*/u', '$1 불일치', $label);
				$groups[$label]['level'] = $f['level'];
				$groups[$label]['names'][] = $p['name'] . (strpos($f['text'], '(') !== false ? ' ' . substr($f['text'], strpos($f['text'], '(')) : '');
			}
		}
		foreach ($groups as $label => $g)
		{
			$tab['warnings'][] = ['level' => $g['level'], 'text' => $label . ': ' . implode(', ', $g['names']), 'scope' => 'people'];
		}

	}

	/**
	 * 열번호 => 머리글 글자 (여러 줄이면 아래 줄 우선, 줄바꿈은 공백)
	 */
	protected static function _headNames(array $rows, array $header_rows): array
	{
		$names = [];
		foreach ($header_rows as $hr)
		{
			foreach ($rows[$hr] ?? [] as $c => $v)
			{
				$v = trim(preg_replace('/\s+/u', ' ', (string)$v));
				if ($v !== '' && $v !== '-')
				{
					$names[$c] = $v;
				}
			}
		}
		return $names;
	}

	/**
	 * 원본 한 줄 저장용 칸 목록 [열번호 => 칸 이름] (같은 이름이 또 나오면 '이름#2')
	 */
	protected static function _cellCols(array $heads): array
	{
		$cols = [];
		$seen = [];
		ksort($heads);
		foreach ($heads as $c => $name)
		{
			$name = trim((string)$name);
			if ($name === '' || $name === '-')
			{
				continue;
			}
			$seen[$name] = ($seen[$name] ?? 0) + 1;
			$cols[$c] = $seen[$name] > 1 ? $name . '#' . $seen[$name] : $name;
		}
		return $cols;
	}

	/**
	 * 원본 한 줄: [칸 이름 => 글자 그대로] (빈 칸도 넣음 → 양식으로 옮길 때 칸이 빠지지 않게)
	 */
	protected static function _cells(array $cells, array $cols): array
	{
		$out = [];
		foreach ($cols as $c => $name)
		{
			$out[$name] = trim((string)($cells[$c] ?? ''));
		}
		return $out;
	}

	/**
	 * [열번호 => 이름] 에서 [[이름, 값], ...] (0원 포함, 순서 유지)
	 */
	protected static function _items(array $cells, array $cols): array
	{
		$items = [];
		foreach ($cols as $c => $label)
		{
			$items[] = [$label, self::num($cells[$c] ?? 0)];
		}
		return $items;
	}

	public static function colName(int $c): string
	{
		$s = '';
		for (; $c > 0; $c = intdiv($c - 1, 26))
		{
			$s = chr(65 + ($c - 1) % 26) . $s;
		}
		return $s . '열';
	}

	/**
	 * SmartA 10 공식 서식 탭 (사업소득·기타소득·일용직)
	 */
	protected static function _official(string $key, array $rows, array &$tab, array $ym_attrs, string $ym_pay): void
	{
		$def = self::TABS[$key];
		$hr = self::_headerRow($rows, $def['key']);
		if (!$hr)
		{
			$tab['warnings'][] = ['level' => 'danger', 'text' => "'{$def['key']}' 머리글을 찾지 못했습니다. 서식이 바뀌었는지 확인해 주세요."];
			return;
		}
		$map = self::_headMap($rows, [$hr]);
		$c_name = self::_col($map, [$def['key']]);
		$c_rrn = self::_col($map, ['주민등록번호', '주민(외국인)등록번호']);
		if ($key === 'daily')
		{
			$c_rrn = $c_rrn ?: self::_col($map, ['주민(외국인)']);
			$c_pay = self::_col($map, ['총지급액']);
			$c_attr = self::_col($map, ['귀속월']);
			$c_paid = self::_col($map, ['지급월']);
			$ded_cols = array_filter([
				self::_col($map, ['고용보험']), self::_col($map, ['국민연금']), self::_col($map, ['건강보험']),
				self::_col($map, ['요양보험']), self::_col($map, ['소득세']), self::_col($map, ['지방소득세']),
			]);
		}
		else
		{
			$c_pay = self::_col($map, ['지급총액']);
			$c_attr = self::_col($map, ['귀속년월']);
			$c_paid = self::_col($map, ['지급년월일']);
			$ded_cols = array_filter([self::_col($map, ['소득세']), self::_col($map, ['지방소득세'])]);
		}
		$heads = self::_headNames($rows, [$hr]);
		$cell_cols = self::_cellCols($heads);
		$tab['heads'] = array_values($cell_cols);
		$tab['header_row'] = $hr;
		$ded_named = [];
		foreach ($ded_cols as $c)
		{
			$ded_named[$c] = $heads[$c] ?? self::colName($c);
		}
		$tab['ded_heads'] = array_values($ded_named);

		$bad_rrn = 0;
		$bad_attr = 0;
		$bad_paid = 0;
		$last_r = max(array_keys($rows) ?: [0]);
		for ($r = $hr + 1; $r <= $last_r; $r++)
		{
			$cells = $rows[$r] ?? [];
			$name = trim($cells[$c_name] ?? '');
			if ($name === '' || self::_isTotalRow($cells))
			{
				continue;
			}
			$ded = 0;
			foreach ($ded_cols as $c)
			{
				$ded += self::num($cells[$c] ?? 0);
			}
			$pay = self::num($cells[$c_pay] ?? 0);
			$rrn = trim($cells[$c_rrn] ?? '');
			$p = [
				'row' => $r,
				'name' => $name,
				'rrn' => self::maskRrn($rrn),
				'rrn_full' => $rrn, // 화면·DB(암호화) 용. 작업 기록(state.json)에는 남기지 않음 (Job::stripRrn)
				'pay' => $pay,
				'ded' => $ded,
				'net' => $pay - $ded,
				'attr' => $c_attr ? trim($cells[$c_attr] ?? '') : '',
				'paid' => $c_paid ? trim($cells[$c_paid] ?? '') : '',
				'ded_items' => self::_items($cells, $ded_named),
				'cells' => self::_cells($cells, $cell_cols),
				'flags' => [],
			];
			// 소득세+지방소득세 (0.18.0 저장 자료 합계용)
			$p['tax'] = 0;
			foreach ($p['ded_items'] as $it)
			{
				if (in_array(preg_replace('/\s+/u', '', (string)$it[0]), ['소득세', '지방소득세'], true))
				{
					$p['tax'] += (int)$it[1];
				}
			}
			if (strlen(preg_replace('/[^0-9]/', '', $rrn)) !== 13)
			{
				$p['flags'][] = ['level' => 'danger', 'text' => '주민번호 13자리 아님'];
				$bad_rrn++;
			}
			if ($c_attr && $ym_attrs && !self::_sameAny($cells[$c_attr] ?? '', $ym_attrs))
			{
				$p['flags'][] = ['level' => 'warn', 'text' => '귀속월 다름 (' . ($cells[$c_attr] ?? '빈칸') . ')'];
				$bad_attr++;
			}
			if ($c_paid && !self::_sameMonth($cells[$c_paid] ?? '', $ym_pay))
			{
				$p['flags'][] = ['level' => 'warn', 'text' => '지급월 다름 (' . ($cells[$c_paid] ?? '빈칸') . ')'];
				$bad_paid++;
			}
			$tab['people'][] = $p;
			$tab['pay'] += $pay;
			$tab['ded'] += $ded;
			$tab['net'] += $pay - $ded;
		}
		$tab['count'] = count($tab['people']);
		if ($bad_rrn)
		{
			$tab['warnings'][] = ['level' => 'danger', 'text' => "주민번호 형식 오류 {$bad_rrn}명 (숫자 13자리)", 'scope' => 'people'];
		}
		if ($bad_attr)
		{
			$tab['warnings'][] = ['level' => 'warn', 'text' => "귀속월이 신고 대상 귀속월과 다름 {$bad_attr}명", 'scope' => 'people'];
		}
		if ($bad_paid)
		{
			$tab['warnings'][] = ['level' => 'warn', 'text' => "지급월이 고른 달과 다름 {$bad_paid}명", 'scope' => 'people'];
		}
	}

	/**
	 * 양식(빈 서식) 칸 배치: ['sheet','header_rows','start'(첫 자료 행),'cols'=>[열 => 칸 이름]]
	 */
	public static function layout(string $path, string $type): ?array
	{
		$sheets = Xlsx::read($path);
		$def = self::TABS[$type] ?? null;
		if (!$def)
		{
			return null;
		}
		$name = self::_findSheet(array_keys($sheets), $def['names']);
		if ($name === null)
		{
			return null;
		}
		$rows = $sheets[$name];
		$hr = self::_headerRow($rows, $def['key']);
		if (!$hr)
		{
			return null;
		}
		$hrs = [$hr];
		if ($type === 'wage')
		{
			foreach ($rows[$hr + 1] ?? [] as $v)
			{
				if (in_array(self::normHead($v), ['기본급', '지급액계', '국민연금'], true))
				{
					$hrs[] = $hr + 1;
					break;
				}
			}
		}
		$cols = self::_cellCols(self::_headNames($rows, $hrs));
		$last = max(array_keys($rows) ?: [0]);
		return ['sheet' => $name, 'header_rows' => $hrs, 'start' => max($hrs) + 1, 'cols' => $cols, 'last_row' => $last];
	}

	public static function sameMonth(string $value, string $ym): bool
	{
		return self::_sameMonth($value, $ym);
	}

	protected static function _sameAny(string $value, array $yms): bool
	{
		foreach ($yms as $ym)
		{
			if (self::_sameMonth($value, (string)$ym))
			{
				return true;
			}
		}
		return false;
	}

	/**
	 * 셀 값이 YYYYMM 달과 같은지 (202610 / 2026-10 / 20261010 / 10 / 엑셀 날짜 일련번호 모두 허용)
	 */
	protected static function _sameMonth(string $value, string $ym): bool
	{
		$value = trim($value);
		if ($value === '' || $ym === '')
		{
			return $ym === '';
		}
		if (preg_match('/^[0-9]{5}(\.[0-9]+)?$/', $value) && (int)$value > 20000 && (int)$value < 80000)
		{
			$value = gmdate('Ymd', ((int)$value - 25569) * 86400);
		}
		$d = preg_replace('/[^0-9]/', '', $value);
		if (strlen($d) >= 6)
		{
			return substr($d, 0, 6) === $ym;
		}
		if (strlen($d) <= 2 && $d !== '')
		{
			return (int)$d === (int)substr($ym, 4, 2);
		}
		return false;
	}
}
