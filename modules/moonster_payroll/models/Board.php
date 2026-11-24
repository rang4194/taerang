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
			if ($cl['status'] !== '' && $cl['status'] !== '대상 아님')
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
		$ob = in_array($r['ob'], self::OB, true) ? $r['ob'] : ($r['state'] === '해지' ? '해지' : ($r['ob'] !== '' ? $r['ob'] : ''));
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
		$sets = [];
		$files = [];
		foreach ($attrs as $a)
		{
			$f = Db::getFile($bizno, $a);
			if ($f)
			{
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
			$views[$a] = self::_view([$a => $people], $pay);
		}
		if (count($sets) > 1)
		{
			$views = ['sum' => self::_view($sets, $pay)] + $views;
		}
		$file_info = [];
		foreach ($files as $a => $f)
		{
			$file_info[$a] = ['filename' => (string)$f->filename, 'regdate' => (string)$f->regdate, 'people' => (int)$f->people];
		}
		return ['row' => $row, 'bizno' => $bizno, 'company' => $company ?: Analyzer::formatBizno($bizno), 'attrs' => array_map('strval', array_keys($sets)), 'views' => $views, 'files' => $file_info];
	}

	/**
	 * 귀속월 묶음 하나 (합계 또는 한 달)의 소득별 표
	 */
	protected static function _view(array $sets, string $pay): array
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
				if ($t === 'wage')
				{
					foreach ($p['pay_items'] ?? [] as [$k, $v])
					{
						$x['allow'][$k] = ($x['allow'][$k] ?? 0) + (int)$v;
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
				if ($v <= 0)
				{
					continue;
				}
				$ty = Dict::allowType((string)$k);
				$allow[] = ['k' => (string)$k, 'v' => $v, 'type' => $ty];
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
				$ins[] = ['k' => $label, 'v' => $v];
				$ins_sum += $v;
			}
			$ded = [];
			foreach ($x['ded'] as $k => $v)
			{
				if ($v > 0)
				{
					$ded[] = ['k' => (string)$k, 'v' => $v];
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
