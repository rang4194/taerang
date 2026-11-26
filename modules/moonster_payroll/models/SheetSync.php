<?php

namespace Rhymix\Modules\Moonster_Payroll\Models;

/**
 * 시트 업데이트하기 (0.17.1)
 *  - diff()   : 보관본과 새로 읽은 값을 지급월 기준 사업장 단위로 비교 (칸 · 전 → 후 · 뜻)
 *  - checks() : 점검 필요 = DB에 그 귀속월 사업·기타·일용소득이 있는데 시트 해당 칸이 빈 사업장 (근로는 안 봄)
 *  - merge()  : 고른 사업장만 새 값, 나머지는 보관본 줄 그대로
 */
class SheetSync
{
	/** 바뀜으로 볼 시트 칸 (수집·소득 칸 말고) */
	public const FIELDS = ['company' => '사업자명', 'state' => '고객상태', 'ob' => '원천의무', 'when' => '당/익월', 'mmemo' => '메모', 'memo_s' => '신고팀 메모'];

	/** 소득 칸 → 뜻 */
	public const KINDS = ['사업' => '사업소득', '기타' => '기타소득', '일용' => '일용소득', '중퇴' => '중도퇴사'];

	/** DB 소득 → 시트 칸 */
	public const DB_KINDS = ['biz' => '사업', 'etc' => '기타', 'daily' => '일용'];

	/**
	 * @return array [사업자번호 => ['bizno','company','items' => [['attr','m','col','from','to','tag','tone']], 'req' => bool]]
	 */
	public static function diff(object $config, string $pay, ?array $old, array $new): array
	{
		$o = self::_targets($config, $pay, $old);
		$n = self::_targets($config, $pay, $new);
		$out = [];
		foreach (array_unique(array_merge(array_keys($o), array_keys($n))) as $bizno)
		{
			$a = $o[$bizno] ?? null;
			$b = $n[$bizno] ?? null;
			$items = [];
			$req = false;
			foreach (self::FIELDS as $k => $label)
			{
				$x = (string)($a[$k] ?? '');
				$y = (string)($b[$k] ?? '');
				if ($a && $b && $x !== $y)
				{
					$items[] = ['attr' => '', 'm' => '', 'col' => $k === 'mmemo' ? (int)substr($pay, 4) . '월 메모' : $label, 'from' => $x, 'to' => $y, 'tag' => '', 'tone' => ''];
				}
			}
			foreach (Sheet::attrsForPay($pay) as $attr)
			{
				$ca = $a['cells'][$attr] ?? null;
				$cb = $b['cells'][$attr] ?? null;
				$m = (int)substr($attr, 4) . '월 귀속';
				$wa = (string)($ca['word'] ?? '');
				$wb = (string)($cb['word'] ?? '');
				if ($wa !== $wb)
				{
					[$tag, $tone] = self::_wordMeaning($wa, $wb);
					if ($tone === 'red')
					{
						$req = true;
					}
					$items[] = ['attr' => $attr, 'm' => $m, 'col' => '수집', 'from' => $wa, 'to' => $wb, 'tag' => $tag, 'tone' => $tone];
				}
				foreach (self::KINDS as $kcol => $klabel)
				{
					$va = (string)($ca['kinds'][$kcol] ?? '');
					$vb = (string)($cb['kinds'][$kcol] ?? '');
					if ($va === $vb || ($wa === '' && $wb === '' ))
					{
						continue;
					}
					$tag = $va === '' ? $klabel . ' 생김' : ($vb === '' ? $klabel . ' 없어짐' : '');
					$items[] = ['attr' => $attr, 'm' => $m, 'col' => $kcol, 'from' => $va, 'to' => $vb, 'tag' => $tag, 'tone' => $va === '' ? 'blue' : ($vb === '' ? 'gray' : '')];
				}
			}
			if (!$items)
			{
				continue;
			}
			$company = (string)($b['company'] ?? $a['company'] ?? '');
			$out[$bizno] = ['bizno' => (string)$bizno, 'company' => $company !== '' ? $company : Analyzer::formatBizno((string)$bizno), 'items' => $items, 'req' => $req];
		}
		return $out;
	}

	protected static function _wordMeaning(string $from, string $to): array
	{
		if ($from === '')
		{
			return ['급여 생김 · 신고 대상', 'green'];
		}
		if ($to === '')
		{
			return ['급여 없어짐', 'gray'];
		}
		$st = Dict::classify($to)['status'];
		if ($st === '재작업')
		{
			return ['다시 마감 필요', 'red'];
		}
		if ($st === '대상 아님')
		{
			return ['할 필요 없음', 'gray'];
		}
		return ['', ''];
	}

	/**
	 * 사업자번호 → 지급월 시트 줄 (payTargets 결과)
	 */
	protected static function _targets(object $config, string $pay, ?array $data): array
	{
		if (!$data)
		{
			return [];
		}
		$r = (new Sheet(clone $config))->useData($data)->payTargets($pay);
		$out = [];
		foreach ($r['rows'] as $row)
		{
			$out[$row['bizno']] = $row;
		}
		return $out;
	}

	/**
	 * 점검 필요: DB에 사업·기타·일용 인원이 있는데 시트 그 귀속월 해당 칸이 빈 곳 (살아 있는 수집 칸의 귀속월만)
	 *
	 * @return array [['bizno','company','m','db','col']]
	 */
	public static function checks(object $config, string $pay, array $data): array
	{
		$attrs = Sheet::attrsForPay($pay);
		$rows = self::_targets($config, $pay, $data);
		$out = [];
		foreach (Db::filesByAttr($attrs) as $attr => $list)
		{
			foreach ($list as $bizno => $f)
			{
				$cell = $rows[$bizno]['cells'][$attr] ?? null;
				if (!$cell || !Board::isLiveCell(Dict::classify((string)($cell['word'] ?? ''))))
				{
					continue;
				}
				$counts = [];
				foreach (explode(',', (string)$f->tab_counts) as $part)
				{
					[$t, $c] = array_pad(explode(':', $part, 2), 2, '0');
					$counts[$t] = (int)$c;
				}
				foreach (self::DB_KINDS as $type => $col)
				{
					if (($counts[$type] ?? 0) > 0 && (string)($cell['kinds'][$col] ?? '') === '')
					{
						$out[] = ['bizno' => (string)$bizno, 'company' => (string)($rows[$bizno]['company'] ?: $f->company), 'm' => (int)substr($attr, 4) . '월 귀속',
							'db' => Export::LABELS[$type] . ' ' . $counts[$type] . '명', 'col' => $col];
					}
				}
			}
		}
		return $out;
	}

	/**
	 * 고른 사업장만 새 값으로 (나머지 바뀐 사업장은 보관본 줄로 되돌림)
	 *  - 머리글이 바뀌었으면 줄 맞추기가 위험하니 전부 새 값 ($all 결과 true)
	 *
	 * @param string[] $keep_old 반영하지 않을 사업자번호
	 * @return array ['values' => [...], 'all' => bool]
	 */
	public static function merge(object $config, string $pay, array $old, array $new, array $keep_old): array
	{
		if (!$keep_old)
		{
			return ['values' => $new['values'], 'all' => true];
		}
		$sheet = (new Sheet(clone $config))->forPay($pay);
		$ro = $sheet->rowsByBizno($old['values']);
		$rn = $sheet->rowsByBizno($new['values']);
		if ($ro['data_start'] !== $rn['data_start'] || array_slice($old['values'], 0, $ro['data_start']) !== array_slice($new['values'], 0, $rn['data_start']))
		{
			return ['values' => $new['values'], 'all' => true];
		}
		$values = $new['values'];
		foreach ($keep_old as $bizno)
		{
			$bizno = (string)$bizno;
			$i_old = $ro['rows'][$bizno] ?? null;
			$i_new = $rn['rows'][$bizno] ?? null;
			if ($i_new !== null && $i_old !== null)
			{
				$values[$i_new] = $old['values'][$i_old];
			}
			elseif ($i_new !== null)
			{
				$values[$i_new] = []; // 새로 생긴 줄 → 아직 안 보이게
			}
			elseif ($i_old !== null)
			{
				$values[] = $old['values'][$i_old]; // 시트에서 지워진 줄 → 보관본 줄 남김
			}
		}
		return ['values' => $values, 'all' => false];
	}
}
