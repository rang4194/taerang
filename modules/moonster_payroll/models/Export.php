<?php

namespace Rhymix\Modules\Moonster_Payroll\Models;

/**
 * 소득별 엑셀 만들기 (DB 에 저장한 사람별 원본 줄 → 빈 양식에 칸 이름으로 옮김) + 만든 파일 다시 읽어 DB 와 맞춰 보기
 *
 *  - 양식: 설정 › 기본에서 올린 것이 있으면 그것, 없으면 모듈에 들어 있는 빈 양식 (tpl/*.xlsx)
 *  - 합산(두 귀속월): 한 탭에 귀속월 순서로 줄을 나눔 (두 달 받은 사람은 두 줄)
 *  - 사업·기타소득 지급일·영수일자: 파일에 날짜가 있으면 그대로, 없으면 전달 귀속분 = 지급월 5일, 그 달 귀속분 = 지급월 25일 (설정에서 바꿈)
 *  - 일용: 귀속월은 줄마다 그 귀속월, 지급월이 비었으면 지급월
 *  - 기타소득: 양식 준비 전이라 만들지 않음 (BLOCKED)
 */
class Export
{
	public const LABELS = ['wage' => '근로소득', 'biz' => '사업소득', 'daily' => '일용소득', 'etc' => '기타소득'];
	public const BLOCKED = ['etc'];

	/** 숫자로 쓰지 않는 칸 (앞자리 0·날짜 글자 유지) */
	public const TEXT_HEADS = ['주민', '코드', '번호', '귀속', '지급월', '년월', '일자', '최종근무일', '구분', '입사', '거주', '외국인', '연말정산', '현장', '주소', '이름', '명'];

	public static function bundled(string $type): string
	{
		return \RX_BASEDIR . 'modules/moonster_payroll/tpl/' . $type . '.xlsx';
	}

	/**
	 * 쓸 양식 경로 (올린 양식 우선)
	 */
	public static function templatePath(string $type): string
	{
		$up = Template::path($type);
		if (is_file($up))
		{
			return $up;
		}
		return self::bundled($type);
	}

	public static function isText(string $head): bool
	{
		foreach (self::TEXT_HEADS as $w)
		{
			if (mb_strpos($head, $w) !== false)
			{
				return true;
			}
		}
		return false;
	}

	/**
	 * 받을 파일 이름: 사업자번호_사업장명_N월지급_(합산|당월|익월)_소득.xlsx
	 *  - 귀속월이 둘 이상이면 합산, 하나면 지급월과 같을 때 당월 아니면 익월
	 */
	public static function fileName(string $bizno, string $company, array $attrs, string $type, string $pay = ''): string
	{
		sort($attrs);
		$pay = $pay !== '' ? $pay : (string)end($attrs);
		$kind = count($attrs) > 1 ? '합산' : ($attrs[0] === $pay ? '당월' : '익월');
		$company = trim(preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]+/u', '', $company));
		$company = preg_replace('/\s+/u', ' ', $company);
		return preg_replace('/[^0-9]/', '', $bizno) . '_' . ($company !== '' ? $company : '사업장') . '_' . (int)substr($pay, 4) . '월지급_' . $kind . '_' . self::LABELS[$type] . '.xlsx';
	}

	/**
	 * 사업소득 지급일 규칙: 그 달 귀속 = 지급월 day_cur 일, 전달 귀속 = 지급월 day_prev 일
	 */
	public static function bizDate(string $attr, string $pay, int $day_prev, int $day_cur): string
	{
		$day = $attr === $pay ? $day_cur : $day_prev;
		$last = (int)date('t', strtotime(substr($pay, 0, 4) . '-' . substr($pay, 4) . '-01'));
		return $pay . sprintf('%02d', min(max(1, $day), $last));
	}

	/**
	 * 사람별 줄 → 양식에 쓸 줄들
	 *
	 * @param array $sets [귀속월 => 그 귀속월 사람 목록(Db::persons 중 이 소득)]
	 * @return array ['rows' => [[칸 이름 => 값]], 'notes' => [...], 'expect' => [[attr, person]]]
	 */
	public static function rows(string $type, array $sets, string $pay, array $tpl_cols, int $day_prev = 5, int $day_cur = 25): array
	{
		ksort($sets);
		$tpl_norm = [];
		foreach ($tpl_cols as $name)
		{
			$tpl_norm[Analyzer::normHead($name)] = $name;
		}
		$rows = [];
		$expect = [];
		$extra = [];
		foreach ($sets as $attr => $people)
		{
			foreach ($people as $p)
			{
				$out = [];
				foreach ((array)($p['cells'] ?? []) as $k => $v)
				{
					$nk = Analyzer::normHead((string)$k);
					if ($type === 'wage' && in_array($nk, ['사원코드', '사번', '부서', '직급', '직위'], true))
					{
						continue;
					}
					if (isset($tpl_norm[$nk]))
					{
						$out[$tpl_norm[$nk]] = (string)$v;
					}
					elseif ((string)$v !== '' && (string)$v !== '0')
					{
						$extra[$k] = ($extra[$k] ?? 0) + 1;
					}
				}
				if ($type === 'wage')
				{
					foreach (['사원코드', '사번', '부서', '직급', '직위'] as $head)
					{
						if (isset($tpl_norm[$head]))
						{
							$out[$tpl_norm[$head]] = in_array($head, ['직급', '직위'], true)
								? (Analyzer::EMP_TYPES[(string)($p['emp_type'] ?? Analyzer::empType((string)($p['rank'] ?? '')))] ?? '')
								: '';
						}
					}
				}
				elseif ($type === 'biz' || $type === 'etc')
				{
					// 기타소득도 사업소득과 같은 지급일 규칙 (팀스 EXCEL_RULE 과 같게, 11-25)
					$date = self::bizDate((string)$attr, $pay, $day_prev, $day_cur);
					// 귀속년월은 저장한 귀속월로 늘 덮음 (합산 줄 구분) · 지급일은 파일에 있으면 그대로, 합산 파일이면 늘 규칙 날짜 (0.18.0)
					foreach (['귀속년월' => (string)$attr, '지급년월일' => $date, '영수일자' => $date] as $h => $fill)
					{
						$name = $tpl_norm[$h] ?? null;
						if ($name !== null && ($h === '귀속년월' || count($sets) > 1 || trim($out[$name] ?? '') === ''))
						{
							$out[$name] = $fill;
						}
					}
				}
				elseif ($type === 'daily')
				{
					// 귀속월은 줄마다 저장한 귀속월, 지급월은 화면 지급월로 늘 덮음
					foreach (['귀속월' => (string)$attr, '지급월' => ($p['source'] ?? '') === 'teams' ? (string)$attr : $pay] as $h => $fill)
					{
						$name = $tpl_norm[$h] ?? null;
						if ($name !== null)
						{
							$out[$name] = $fill;
						}
					}
				}
				$rows[] = $out;
				$expect[] = [(string)$attr, $p];
			}
		}
		$notes = [];
		foreach ($extra as $k => $n)
		{
			$notes[] = '양식에 없는 칸 "' . $k . '" ' . $n . '줄은 옮기지 못함';
		}
		return ['rows' => $rows, 'notes' => $notes, 'expect' => $expect];
	}

	/**
	 * 엑셀 만들기 + 확인
	 *
	 * @param array $sets [귀속월 => 사람 목록]
	 * @return array ['path','filename','checks' => [['k','v','ok']], 'ok' => bool]
	 * @throws \Exception
	 */
	public static function build(string $type, string $bizno, string $company, array $sets, string $pay, string $dest, int $day_prev = 5, int $day_cur = 25): array
	{
		if (in_array($type, self::BLOCKED, true))
		{
			throw new \Exception(self::LABELS[$type] . ' 엑셀 만들기는 막혀 있습니다 (양식 준비 전).');
		}
		$tpl = self::templatePath($type);
		if (!is_file($tpl))
		{
			throw new \Exception(self::LABELS[$type] . ' 양식 파일이 없습니다.');
		}
		$layout = Analyzer::layout($tpl, $type);
		if (!$layout)
		{
			throw new \Exception(self::LABELS[$type] . ' 양식에서 머리글을 찾지 못했습니다.');
		}
		$built = self::rows($type, $sets, $pay, array_values($layout['cols']), $day_prev, $day_cur);
		$col_of = array_flip($layout['cols']);

		$cells = [];
		$r = $layout['start'];
		$sums = [];
		foreach ($built['rows'] as $row)
		{
			foreach ($row as $name => $v)
			{
				$c = $col_of[$name];
				$num = !self::isText($name) && preg_match('/^-?[0-9]+(\.[0-9]+)?$/', str_replace(',', '', $v));
				$val = $num ? (strpos($v, '.') !== false ? (float)str_replace(',', '', $v) : (int)str_replace(',', '', $v)) : $v;
				$cells[Xlsx::colLetter($c) . $r] = $val;
				if ($num)
				{
					$sums[$c] = ($sums[$c] ?? 0) + $val;
				}
			}
			$r++;
		}
		// 근로소득은 원래 서식처럼 마지막에 합계 줄
		if ($type === 'wage' && $built['rows'])
		{
			$cells['A' . $r] = '합계';
			foreach ($sums as $c => $v)
			{
				if ($c > 4)
				{
					$cells[Xlsx::colLetter($c) . $r] = $v;
				}
			}
		}

		// 양식에 자료 줄이 남아 있으면 먼저 비움
		$tmp = $dest . '.tpl';
		Xlsx::patch($tpl, $tmp, $layout['sheet'], [], [], $layout['start']);
		try
		{
			Xlsx::patch($tmp, $dest, $layout['sheet'], $cells);
		}
		finally
		{
			@unlink($tmp);
		}
		// 값이 들어간 줄만 서식 (테두리·줄무늬·맞춤·쉼표·열 너비) · 실패해도 파일은 그대로 받음
		if ($built['rows'])
		{
			$kinds = [];
			foreach ($layout['cols'] as $c => $name)
			{
				$num = false;
				foreach ($built['rows'] as $row)
				{
					$v = str_replace(',', '', (string)($row[$name] ?? ''));
					$num = $num || ($v !== '' && is_numeric($v));
				}
				$kinds[$c] = $num && !self::isText($name) ? 'n' : (preg_match('/주소|소득구분|현장명/u', $name) ? 'l' : 'c');
			}
			$last = $layout['start'] + count($built['rows']) - 1 + ($type === 'wage' ? 1 : 0);
			try
			{
				Xlsx::style($dest, $layout['sheet'], $layout['start'], $last, max(array_keys($layout['cols'])), $kinds, $type === 'wage' ? $last : 0);
			}
			catch (\Exception $e)
			{
				// 서식은 보기용이라 넘어감
			}
		}
		$checks = self::verify($type, $dest, $built['expect'], $built['notes']);
		return [
			'path' => $dest,
			'filename' => self::fileName($bizno, $company, array_keys($sets), $type, $pay),
			'checks' => $checks,
			'ok' => !array_filter($checks, function ($c) { return !$c['ok']; }),
		];
	}

	protected static function _digits(string $s): string
	{
		return preg_replace('/[^0-9]/', '', $s);
	}

	/**
	 * 만든 파일을 다시 읽어 DB 값과 비교
	 *  인원, 금액 합계, 소득세·지방소득세 합계, 사람별(이름·주민번호·금액·귀속월), 날짜 빈칸, 양식에 못 옮긴 칸
	 */
	public static function verify(string $type, string $path, array $expect, array $notes = []): array
	{
		$checks = [];
		$a = Analyzer::analyze($path, [], '');
		$tab = $a['tabs'][$type] ?? null;
		$got = $tab ? $tab['people'] : [];
		$fmt = function ($n) { return number_format((int)$n); };

		$checks[] = ['k' => '인원', 'v' => '파일 ' . count($got) . '줄 · DB ' . count($expect) . '줄', 'ok' => count($got) === count($expect)];

		$db_pay = 0;
		$db_tax = 0;
		$db_local = 0;
		foreach ($expect as [$attr, $p])
		{
			$db_pay += (int)$p['pay'];
			$db_tax += Analyzer::num($p['cells']['소득세'] ?? 0);
			$db_local += Analyzer::num($p['cells']['지방소득세'] ?? 0);
		}
		$f_pay = 0;
		$f_tax = 0;
		$f_local = 0;
		foreach ($got as $g)
		{
			$f_pay += (int)$g['pay'];
			$f_tax += Analyzer::num($g['cells']['소득세'] ?? 0);
			$f_local += Analyzer::num($g['cells']['지방소득세'] ?? 0);
		}
		$pay_label = $type === 'wage' ? '지급액계' : ($type === 'daily' ? '총지급액' : '지급총액');
		$checks[] = ['k' => $pay_label, 'v' => '파일 ' . $fmt($f_pay) . ' · DB ' . $fmt($db_pay), 'ok' => $f_pay === $db_pay];
		$checks[] = ['k' => '소득세·지방', 'v' => '파일 ' . $fmt($f_tax) . ' · ' . $fmt($f_local) . ' · DB ' . $fmt($db_tax) . ' · ' . $fmt($db_local), 'ok' => $f_tax === $db_tax && $f_local === $db_local];

		// 사람별: 같은 순서로 비교
		$bad = [];
		$blank = [];
		foreach ($expect as $i => [$attr, $p])
		{
			$g = $got[$i] ?? null;
			$who = ($p['name'] ?? '?') . ' · ' . (int)substr($attr, 4) . '월 귀속';
			if (!$g)
			{
				$bad[] = $who . ' · 파일에 없음';
				continue;
			}
			if (Analyzer::normName((string)$g['name']) !== Analyzer::normName((string)$p['name']))
			{
				$bad[] = $who . ' · 이름 ' . $g['name'];
			}
			if ($type !== 'wage' && self::_digits((string)($g['rrn_full'] ?? '')) !== self::_digits((string)($p['rrn_full'] ?? '')))
			{
				$bad[] = $who . ' · 주민번호 다름';
			}
			if ((int)$g['pay'] !== (int)$p['pay'])
			{
				$bad[] = $who . ' · ' . $pay_label . ' ' . $fmt($g['pay']) . ' ≠ DB ' . $fmt($p['pay']);
			}
			if ($type === 'wage')
			{
				foreach (['공제액계' => 'ded', '차인지급액' => 'net'] as $h => $k)
				{
					if ((int)($g[$k] ?? 0) !== (int)($p[$k] ?? 0))
					{
						$bad[] = $who . ' · ' . $h . ' ' . $fmt($g[$k] ?? 0) . ' ≠ DB ' . $fmt($p[$k] ?? 0);
					}
				}
			}
			$ga = $type === 'daily' ? ($g['cells']['귀속월'] ?? '') : ($g['cells']['귀속년월'] ?? '');
			if ($type !== 'wage' && !Analyzer::sameMonth((string)$ga, $attr))
			{
				$bad[] = $who . ' · 귀속월 ' . ($ga !== '' ? $ga : '빈칸');
			}
			$need = ($type === 'biz' || $type === 'etc') ? ['지급년월일', '영수일자'] : ($type === 'daily' ? ['지급월', '근무일수'] : []);
			foreach ($need as $h)
			{
				if (trim((string)($g['cells'][$h] ?? '')) === '')
				{
					$blank[] = $who . ' · ' . $h . ' 빈칸';
				}
			}
		}
		$checks[] = ['k' => '사람별', 'v' => $bad ? implode(' / ', array_slice($bad, 0, 5)) . (count($bad) > 5 ? ' 외 ' . (count($bad) - 5) . '건' : '') : '이름·주민번호·금액·귀속월 모두 같음', 'ok' => !$bad];
		if ($type !== 'wage')
		{
			$checks[] = ['k' => '필수 칸', 'v' => $blank ? implode(' / ', array_slice($blank, 0, 5)) : '빈칸 없음', 'ok' => !$blank];
		}
		foreach ($notes as $n)
		{
			$checks[] = ['k' => '못 옮긴 칸', 'v' => $n, 'ok' => false];
		}
		return $checks;
	}
}
