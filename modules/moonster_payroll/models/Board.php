<?php

namespace Rhymix\Modules\Moonster_Payroll\Models;

/**
 * 화면 자료 만들기 (지급월 기준)
 *  - list()   : 사업장 현황·업로드 화면 (시트 줄 + 수집 단어 분류 + DB 업로드 여부)
 *  - detail() : 사업장 상세 (귀속월별·소득별 합계, 근로 수당·공제 칩, 엑셀 받기 버튼)
 */
class Board
{
	public const OB = ['월별', '반기', '해지'];
	public const INSURANCE = ['국민연금' => '국민연금', '건강보험' => '건강보험', '장기요양' => '장기요양보험', '고용보험' => '고용보험'];
	public const TAX_HEADS = ['소득세', '지방소득세'];

	public static function monthLabel(string $attr): string
	{
		return (int)substr($attr, 4) . '월';
	}

	/**
	 * 시트 보관본으로만 만듦 (시트를 새로 읽지 않음). 보관본이 없으면 error = 'not_loaded'
	 *
	 * @param array|null $data 보관본 대신 쓸 시트 값
	 * @return array ['rows','attrs','labels','error','fetched','hash','hidden','tab','mmemo_found','meta']
	 */
	public static function list(string $pay, ?array $data = null): array
	{
		$attrs = Sheet::attrsForPay($pay);
		$out = ['rows' => [], 'attrs' => $attrs, 'labels' => [], 'error' => '', 'fetched' => 0, 'stale' => false, 'hash' => '', 'hidden' => 0, 'tab' => Config::tabFor(Config::get(), $pay), 'mmemo_found' => false, 'meta' => []];
		$config = Config::get();
		$sheet = null;
		if (!Config::isReady($config))
		{
			$out['error'] = 'not_ready';
		}
		else
		{
			try
			{
				$sheet = (new Sheet($config))->useData($data)->payTargets($pay);
				foreach (['fetched', 'hash', 'hidden', 'tab', 'mmemo_found', 'meta'] as $k)
				{
					$out[$k] = $sheet[$k];
				}
			}
			catch (\Exception $e)
			{
				$out['error'] = $e->getCode() === 404 ? 'not_loaded' : $e->getMessage();
			}
		}
		$files = Db::filesByAttr($attrs);
		$seen = [];
		foreach ($sheet['rows'] ?? [] as $r)
		{
			$seen[$r['bizno']] = true;
			$out['rows'][] = self::_row($r, $files, $pay, $attrs);
		}
		// 시트 목록에 없는데 올린 자료
		foreach ($files as $attr => $list)
		{
			foreach ($list as $bizno => $f)
			{
				if (isset($seen[$bizno]))
				{
					continue;
				}
				$seen[$bizno] = true;
				$r = ['sheet_row' => 0, 'bizno' => (string)$bizno, 'company' => (string)$f->company, 'ceo' => '', 'state' => '', 'ob' => '', 'when' => '', 'base_attr' => $attr,
					'memo_n' => '', 'memo_s' => '', 'mmemo' => '', 'pass' => '', 'cells' => []];
				$row = self::_row($r, $files, $pay, $attrs);
				$row['extra'] = true;
				$out['rows'][] = $row;
			}
		}
		return $out;
	}

	protected static function _row(array $r, array $files, string $pay, array $attrs): array
	{
		$cells = [];
		$live = 0;
		$note = [];
		foreach ($r['cells'] as $attr => $c)
		{
			$cl = Dict::classify($c['word']);
			if (!empty($c['kinds']['중퇴']))
			{
				$note['중도퇴사'] = true;
			}
			if ($cl['status'] === '참고')
			{
				$note[$cl['word']] = true;
			}
			if (self::isLiveCell($cl))
			{
				$live++;
			}
			$cells[] = [
				'attr' => (string)$attr,
				'label' => self::monthLabel((string)$attr) . ' 귀속',
				'word' => $cl['word'],
				'key' => $cl['key'],
				'status' => $cl['status'],
				'tags' => $cl['tags'],
				'nextm' => $r['when'] === '익월' && (string)$attr === $attrs[0],
				'col' => $c['col'],
				'up' => isset($files[$attr][$r['bizno']]),
			];
		}
		$up = [];
		foreach ($attrs as $a)
		{
			if (isset($files[$a][$r['bizno']]))
			{
				$up[$a] = ['people' => (int)$files[$a][$r['bizno']]->people, 'regdate' => (string)$files[$a][$r['bizno']]->regdate, 'filename' => (string)$files[$a][$r['bizno']]->filename];
			}
		}
		$ob = $r['state'] === '해지' ? '해지' : (string)$r['ob'];
		return [
			'bizno' => $r['bizno'],
			'bizno_fmt' => Analyzer::formatBizno($r['bizno']),
			'company' => $r['company'] !== '' ? $r['company'] : Analyzer::formatBizno($r['bizno']),
			'ceo' => $r['ceo'],
			'state' => $r['state'],
			'ob' => $ob,
			'when' => $r['when'],
			'sheet_row' => $r['sheet_row'],
			'cells' => $cells,
			'sum' => $live >= 2,
			'mmemo' => $r['mmemo'],
			'mk' => Dict::memoTags($r['mmemo']),
			'memo' => $r['memo_s'],
			'sk' => Dict::memoTags($r['memo_s']),
			'note' => implode(', ', array_keys($note)),
			'up' => $up,
			'extra' => false,
		];
	}

	public static function isLiveCell(array $cell): bool
	{
		return trim((string)($cell['word'] ?? '')) !== '' && ($cell['status'] ?? '') !== '대상 아님';
	}

	public static function liveAttrs(array $row): array
	{
		return array_values(array_unique(array_column(array_filter($row['cells'] ?? [], [self::class, 'isLiveCell']), 'attr')));
	}

	public static function exportAttrs(?array $row, string $pay): array
	{
		if (!$row || !empty($row['extra']))
		{
			return [$pay];
		}
		return array_values(array_intersect(Sheet::attrsForPay($pay), self::liveAttrs($row)));
	}

	public static function findRow(array $list, string $bizno): ?array
	{
		foreach ($list['rows'] as $r)
		{
			if ($r['bizno'] === $bizno)
			{
				return $r;
			}
		}
		return null;
	}

	/**
	 * 사업장 상세
	 *
	 * @return array ['row','attrs' => [귀속월...], 'views' => ['sum'|귀속월 => [...]], 'company']
	 */
	public static function detail(string $bizno, string $pay, ?array $row): array
	{
		$attrs = Sheet::attrsForPay($pay);
		$allowed = self::exportAttrs($row, $pay);
		$sets = array_fill_keys($allowed ?: [$pay], []);
		$files = [];
		$other = [];
		foreach ($attrs as $a)
		{
			$f = Db::getFile($bizno, $a);
			if ($f)
			{
				if (!in_array($a, $allowed, true))
				{
					$other[] = $a;
					continue;
				}
				$files[$a] = $f;
				$sets[$a] = Db::persons((int)$f->file_srl);
			}
		}
		$company = $row['company'] ?? '';
		if ($company === '' || $company === Analyzer::formatBizno($bizno))
		{
			foreach ($files as $f)
			{
				$company = (string)$f->company ?: $company;
			}
		}
		$views = [];
		foreach ($sets as $a => $people)
		{
			$views[$a] = self::_view([$a => $people], $pay, $bizno);
		}
		if (count($sets) > 1)
		{
			$views = ['sum' => self::_view($sets, $pay, $bizno)] + $views;
		}
		$file_info = [];
		foreach ($files as $a => $f)
		{
			$file_info[$a] = ['source' => (string)$f->source, 'snapshot_incomplete' => !empty(json_decode((string)$f->meta, true)['snapshot_incomplete']), 'filename' => (string)$f->filename, 'regdate' => (string)$f->regdate, 'people' => (int)$f->people];
		}
		return ['row' => $row, 'bizno' => $bizno, 'company' => $company ?: Analyzer::formatBizno($bizno), 'attrs' => array_map('strval', array_keys($sets)), 'views' => $views, 'files' => $file_info, 'other_attrs' => $other];
	}

	/**
	 * 귀속월 묶음 하나 (합계 또는 한 달)의 소득별 표
	 */
	protected static function _view(array $sets, string $pay, string $bizno): array
	{
		$types = [];
		$order = ['wage', 'daily', 'biz', 'etc'];
		foreach ($order as $t)
		{
			$types[$t] = ['key' => $t, 'label' => Export::LABELS[$t], 'people' => 0, 'pay' => 0, 'tax' => 0, 'local' => 0, 'net' => 0, 'nosub' => 0,
				'allow' => [], 'ins' => [], 'ded' => [], 'attrs' => []];
		}
		foreach ($sets as $attr => $people)
		{
			foreach ($people as $p)
			{
				$t = $p['type'];
				if (!isset($types[$t]))
				{
					continue;
				}
				$x = &$types[$t];
				$x['people']++;
				$x['pay'] += (int)$p['pay'];
				$x['net'] += (int)$p['net'];
				$x['tax'] += Analyzer::num($p['cells']['소득세'] ?? 0);
				$x['local'] += Analyzer::num($p['cells']['지방소득세'] ?? 0);
				$x['attrs'][$attr] = true;
				foreach ($p['missing_amounts'] ?? [] as $head)
				{
					$x['missing'][$head] = true;
				}
				if ($t !== 'wage')
				{
					$name = (string)($p['income_name'] ?? $p['cells']['소득구분'] ?? '');
					$x['details'][] = [
						'person' => (string)($p['name'] ?? ''), 'name' => $name, 'missing_name' => ($name === '' || ctype_digit($name)) && in_array($t, ['biz', 'etc'], true),
						'cost' => $p['necessary_expense'] ?? $p['cells']['필요경비'] ?? null,
						'pay' => $p['pay'], 'employment' => $p['employment_insurance'] ?? null,
						'industrial' => $p['industrial_insurance'] ?? null,
						'work_days' => $p['cells']['근무일수'] ?? null, 'last_day' => $p['cells']['최종근무일'] ?? null,
					];
				}
				if ($t === 'wage')
				{
					foreach ($p['pay_items'] ?? [] as [$k, $v])
					{
						$x['allow'][$k] = ($x['allow'][$k] ?? 0) + (int)$v;
						$rule = Dict::allowType((string)$k, $bizno);
						$taxFree = $p['tax_free'][$k] ?? null;
						if ($v != 0 && $rule !== '' && is_bool($taxFree) && $taxFree !== ($rule !== '과세'))
						{
							$x['allow_conflict'][$k] = $taxFree;
						}
					}
					foreach ($p['ded_items'] ?? [] as [$k, $v])
					{
						$n = Analyzer::normHead((string)$k);
						if (in_array($n, self::TAX_HEADS, true))
						{
							continue;
						}
						$ins = null;
						foreach (self::INSURANCE as $w => $label)
						{
							if (mb_strpos($n, $w) === 0)
							{
								$ins = $label;
								break;
							}
						}
						if ($ins !== null)
						{
							$x['ins'][$ins] = ($x['ins'][$ins] ?? 0) + (int)$v;
						}
						else
						{
							$x['ded'][$k] = ($x['ded'][$k] ?? 0) + (int)$v;
						}
					}
				}
				unset($x);
			}
		}
		$total = ['people' => 0, 'pay' => 0, 'tax' => 0, 'local' => 0, 'nosub' => 0];
		$list = [];
		foreach ($types as $t => $x)
		{
			if (!$x['people'])
			{
				continue;
			}
			$allow = [];
			foreach ($x['allow'] as $k => $v)
			{
				if ($v === 0 && empty($x['missing'][$k]))
				{
					continue;
				}
				$ty = Dict::allowType((string)$k, $bizno);
				$reason = $ty === '' ? '처음 본 수당' : '';
				if (isset($x['allow_conflict'][$k]))
				{
					$reason = $x['allow_conflict'][$k] ? '팀스는 비과세로 보냈어요' : '팀스는 과세로 보냈어요';
					$ty = '';
				}
				$allow[] = ['k' => (string)$k, 'v' => isset($x['missing'][$k]) ? null : $v, 'type' => $ty, 'reason' => $reason];
				if ($reason !== '')
				{
					$total['allow_warning'] = true;
				}
				if ($ty === '미제출비과세')
				{
					$x['nosub'] += $v;
				}
			}
			$ins = [];
			$ins_sum = 0;
			foreach (self::INSURANCE as $label)
			{
				$v = (int)($x['ins'][$label] ?? 0);
				$ins[] = ['k' => $label, 'v' => isset($x['missing'][$label]) || ($label === '장기요양' && isset($x['missing']['장기요양보험료'])) ? null : $v];
				$ins_sum += $v;
			}
			$ded = [];
			foreach ($x['ded'] as $k => $v)
			{
				if ($v != 0 || isset($x['missing'][$k]))
				{
					$ded[] = ['k' => (string)$k, 'v' => isset($x['missing'][$k]) ? null : $v];
				}
			}
			$x['allow'] = $allow;
			$x['ins'] = $ins;
			$x['ins_sum'] = $ins_sum;
			$x['ded'] = $ded;
			$x['attrs'] = array_map('strval', array_keys($x['attrs']));
			sort($x['attrs']);
			$list[] = $x;
			if ($t !== 'daily')
			{
				$total['people'] += $x['people'];
				$total['pay'] += $x['pay'] - $x['nosub'];
				foreach (['지급액계' => 'pay', '지급총액' => 'pay', '소득세' => 'tax', '지방소득세' => 'local'] as $head => $field)
				{
					if (!empty($x['missing'][$head]))
					{
						$total['missing'][$field] = true;
					}
				}
				$total['tax'] += $x['tax'];
				$total['local'] += $x['local'];
				$total['nosub'] += $x['nosub'];
			}
		}
		return ['types' => $list, 'total' => $total, 'attrs' => array_map('strval', array_keys($sets))];
	}

	/**
	 * 처음 본 수당 (수당 항목 표에 없는 근로소득 수당 칸): [수당 이름 => 곳 수]
	 *
	 * @param array $analyses 방금 분석한 결과들
	 */
	public static function unknownAllowances(array $analyses): array
	{
		$found = [];
		foreach ($analyses as $a)
		{
			$names = [];
			foreach ($a['tabs']['wage']['people'] ?? [] as $p)
			{
				foreach ($p['pay_items'] ?? [] as [$k, $v])
				{
					if ((int)$v > 0 && Dict::allowType((string)$k) === '')
					{
						$names[(string)$k] = true;
					}
				}
			}
			foreach ($names as $k => $_)
			{
				$found[$k] = ($found[$k] ?? 0) + 1;
			}
		}
		return $found;
	}
}
