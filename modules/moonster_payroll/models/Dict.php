<?php

namespace Rhymix\Modules\Moonster_Payroll\Models;

/**
 * 분류 관리 (메인 탭 "분류 관리", 로그인해 이 화면을 쓰는 사람 누구나 고침 · 고친 사람·시각 기록)
 *  - word  : 시트 수집 칸 단어 → 상태 (name=단어, value=상태, tags=반기·익월 꼬리표, inc=Y 이면 '포함'으로 맞춤)
 *  - memo  : 메모 키워드 묶음 (name=묶음 이름, words=쉼표로 나눈 키워드)
 *  - allow : 근로소득 수당 칸 → 종류 (name=수당 이름, value=과세/제출비과세/미제출비과세, inc=Y 이면 이름 포함)
 */
class Dict
{
	public const STATUSES = ['작업 필요', '재작업', '신고 대기', '완료', '대상 아님', '참고'];
	public const ALLOW_TYPES = ['과세', '제출비과세', '미제출비과세'];
	public const KINDS = ['word', 'memo', 'allow'];

	/** 상태 색 [바탕, 글자, 점] */
	public const COLORS = [
		'작업 필요' => ['#e6effc', '#1f4f99', '#2f6fd6'],
		'재작업' => ['#fdeedf', '#8a4300', '#e07a1f'],
		'신고 대기' => ['#fdf5d6', '#6b5200', '#d9a800'],
		'완료' => ['#e3f4e8', '#1d6b3a', '#2e9c57'],
		'대상 아님' => ['#eceef2', '#4a5263', '#8a92a1'],
		'참고' => ['#efe8fb', '#5a3d99', '#7a5cc2'],
		'미분류' => ['#fbe4e4', '#9b1c1c', '#d23b3b'],
	];

	/** 처음 설치할 때 넣는 값 (목업에서 정한 기본값) */
	public const DEFAULTS = [
		'word' => [
			['요청', '재작업', ''], ['코드오류', '재작업', ''], ['검토완료', '신고 대기', ''], ['마감', '신고 대기', ''],
			['반기마감', '신고 대기', '반기'], ['익월마감', '신고 대기', '익월'], ['익월반기마감', '신고 대기', '익월,반기'],
			['신고완료', '완료', ''], ['반기신고완료', '완료', '반기'], ['익월신고완료', '완료', '익월'], ['익월반기신고완료', '완료', '익월,반기'],
			['신고완료(환급신청)', '완료', ''], ['상반기급여없음', '대상 아님', '반기'], ['취소', '대상 아님', ''], ['익월', '대상 아님', '익월'],
			['해지', '대상 아님', ''], ['중도퇴사', '참고', ''],
		],
		'memo' => [
			['확인완료', '확인완료'], ['신고 필요', '신고필요, 신고 필요'], ['환급', '환급'], ['위하고 반영', '위하고'],
			['퇴직소득', '퇴직소득, 중간정산'], ['수정·기한후', '수정신고, 기한후'], ['납부', '차액납부, 납부'],
		],
		'allow' => [
			['기본급', '과세', 'N'], ['상여', '과세', 'N'], ['연장근로수당', '제출비과세', 'N'], ['야간근로수당', '제출비과세', 'N'],
			['보육수당', '제출비과세', 'Y'], ['연구활동비', '제출비과세', 'N'], ['식대', '미제출비과세', 'Y'], ['자가운전', '미제출비과세', 'Y'],
		],
	];

	protected static $cache = [];

	/**
	 * 비어 있는 종류만 기본값 넣기
	 */
	public static function seed(): void
	{
		foreach (self::DEFAULTS as $kind => $rows)
		{
			$n = Db::one('SELECT COUNT(*) AS n FROM moonster_payroll_dict WHERE kind = ?', [$kind]);
			if ($n && (int)$n->n > 0)
			{
				continue;
			}
			$list = [];
			foreach ($rows as $r)
			{
				if ($kind === 'word')
				{
					$list[] = ['name' => $r[0], 'value' => $r[1], 'tags' => $r[2], 'inc' => 'N'];
				}
				elseif ($kind === 'memo')
				{
					$list[] = ['name' => $r[0], 'words' => $r[1]];
				}
				else
				{
					$list[] = ['name' => $r[0], 'value' => $r[1], 'inc' => $r[2]];
				}
			}
			self::replace($kind, $list, false);
		}
	}

	/**
	 * 한 종류 전체 [['dict_srl','name','value','tags','inc','words','nick','updated'], ...]
	 */
	public static function get(string $kind): array
	{
		if (isset(self::$cache[$kind]))
		{
			return self::$cache[$kind];
		}
		$rows = [];
		if (Db::tablesReady())
		{
			foreach (Db::all('SELECT * FROM moonster_payroll_dict WHERE kind = ? ORDER BY list_order, dict_srl', [$kind]) as $r)
			{
				$rows[] = [
					'dict_srl' => (int)$r->dict_srl, 'name' => (string)$r->name, 'value' => (string)$r->value,
					'tags' => (string)$r->tags, 'inc' => (string)$r->inc === 'Y' ? 'Y' : 'N', 'words' => (string)$r->words,
					'nick' => (string)$r->nick, 'updated' => (string)$r->updated,
				];
			}
		}
		return self::$cache[$kind] = $rows;
	}

	/**
	 * 한 종류 전체를 새 목록으로 (바뀐 줄만 고친 사람·시각을 새로 씀)
	 */
	public static function replace(string $kind, array $list, bool $log = true): array
	{
		$me = \Context::get('logged_info');
		$member_srl = (int)($me->member_srl ?? 0);
		$nick = mb_substr((string)($me->nick_name ?? ''), 0, 80);
		$old = [];
		foreach (Db::all('SELECT * FROM moonster_payroll_dict WHERE kind = ?', [$kind]) as $r)
		{
			$old[(string)$r->name] = $r;
		}
		$clean = [];
		foreach ($list as $item)
		{
			$name = trim(preg_replace('/\s+/u', ' ', (string)($item['name'] ?? '')));
			if ($name === '' || isset($clean[$name]))
			{
				continue;
			}
			$value = trim((string)($item['value'] ?? ''));
			if ($kind === 'word' && !in_array($value, self::STATUSES, true))
			{
				continue;
			}
			if ($kind === 'allow' && !in_array($value, self::ALLOW_TYPES, true))
			{
				continue;
			}
			$tags = implode(',', array_values(array_intersect(['익월', '반기'], array_map('trim', explode(',', str_replace(['·', ' '], [',', ''], (string)($item['tags'] ?? '')))))));
			$words = implode(', ', array_values(array_filter(array_map('trim', explode(',', (string)($item['words'] ?? ''))), 'strlen')));
			$clean[$name] = ['name' => mb_substr($name, 0, 200), 'value' => $value, 'tags' => $tags, 'inc' => ($item['inc'] ?? 'N') === 'Y' ? 'Y' : 'N', 'words' => $words];
		}
		$changes = [];
		Db::exec('DELETE FROM moonster_payroll_dict WHERE kind = ?', [$kind]);
		$order = 0;
		foreach ($clean as $name => $c)
		{
			$o = $old[$name] ?? null;
			$same = $o && (string)$o->value === $c['value'] && (string)$o->tags === $c['tags'] && (string)$o->inc === $c['inc'] && (string)$o->words === $c['words'];
			if (!$same)
			{
				$changes[] = ($o ? '고침 ' : '추가 ') . $name . ($c['value'] !== '' ? ' → ' . $c['value'] : '') . ($c['words'] !== '' ? ' (' . $c['words'] . ')' : '');
			}
			Db::exec('INSERT INTO moonster_payroll_dict (dict_srl, kind, name, value, tags, inc, words, list_order, member_srl, nick, updated) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
				(int)getNextSequence(), $kind, $c['name'], $c['value'], $c['tags'], $c['inc'], $c['words'], ++$order,
				$same ? (int)$o->member_srl : $member_srl, $same ? (string)$o->nick : $nick, $same ? (string)$o->updated : date('YmdHis'),
			]);
		}
		foreach ($old as $name => $o)
		{
			if (!isset($clean[$name]))
			{
				$changes[] = '삭제 ' . $name;
			}
		}
		unset(self::$cache[$kind]);
		if ($log && $changes)
		{
			Db::log('dict_' . $kind, '', ['changes' => $changes]);
		}
		return $changes;
	}

	/**
	 * 한 줄만 넣거나 바꾸기 (현황·상세·업로드 화면에서 바로 분류할 때)
	 */
	public static function set(string $kind, string $name, string $value, string $tags = '', string $inc = 'N'): void
	{
		$list = self::get($kind);
		$found = false;
		foreach ($list as &$r)
		{
			if ($r['name'] === $name)
			{
				$r['value'] = $value;
				$found = true;
			}
		}
		unset($r);
		if (!$found)
		{
			array_unshift($list, ['name' => $name, 'value' => $value, 'tags' => $tags, 'inc' => $inc]);
		}
		self::replace($kind, $list);
	}

	public static function norm(string $s): string
	{
		return preg_replace('/\s+/u', '', $s);
	}

	/**
	 * 수집 칸 글자 → ['key' => 칩 이름, 'status' => 상태, 'tags' => [...], 'word' => 원래 글자]
	 *  - 빈칸: status ''
	 *  - 날짜(10/27, 2026-10-27, 10.27): 작업 필요, key '날짜'
	 *  - 표의 단어와 정확히 같으면 그 상태, 아니면 '포함'을 켠 단어가 들어 있으면 그 상태
	 *  - 그 밖: 미분류
	 */
	public static function classify(string $word): array
	{
		$w = trim($word);
		if ($w === '')
		{
			return ['key' => '', 'status' => '', 'tags' => [], 'word' => ''];
		}
		if (preg_match('/^(20[0-9]{2}[\-\.\/])?[0-9]{1,2}[\-\.\/][0-9]{1,2}\.?$/', $w))
		{
			return ['key' => '날짜', 'status' => '작업 필요', 'tags' => [], 'word' => $w];
		}
		$n = self::norm($w);
		$hit = null;
		foreach (self::get('word') as $r)
		{
			if (self::norm($r['name']) === $n)
			{
				$hit = $r;
				break;
			}
		}
		if (!$hit)
		{
			foreach (self::get('word') as $r)
			{
				if ($r['inc'] === 'Y' && mb_strpos($n, self::norm($r['name'])) !== false)
				{
					$hit = $r;
					break;
				}
			}
		}
		if (!$hit)
		{
			return ['key' => $w, 'status' => '미분류', 'tags' => [], 'word' => $w];
		}
		return ['key' => $hit['name'], 'status' => $hit['value'], 'tags' => array_values(array_filter(explode(',', $hit['tags']))), 'word' => $w];
	}

	/**
	 * 수당 칸 이름 → 종류 ('' = 표에 없음 = 처음 본 수당, 과세로 계산)
	 */
	public static function allowType(string $head): string
	{
		$n = self::norm($head);
		foreach (self::get('allow') as $r)
		{
			if (self::norm($r['name']) === $n)
			{
				return $r['value'];
			}
		}
		foreach (self::get('allow') as $r)
		{
			if ($r['inc'] === 'Y' && $r['name'] !== '' && mb_strpos($n, self::norm($r['name'])) !== false)
			{
				return $r['value'];
			}
		}
		return '';
	}

	/**
	 * 메모 → 들어 있는 키워드 묶음 이름들 (없으면 ['키워드 없음'])
	 */
	public static function memoTags(string $memo): array
	{
		$memo = trim($memo);
		if ($memo === '')
		{
			return [];
		}
		$m = self::norm($memo);
		$tags = [];
		foreach (self::get('memo') as $r)
		{
			foreach (explode(',', $r['words']) as $w)
			{
				$w = self::norm($w);
				if ($w !== '' && mb_strpos($m, $w) !== false)
				{
					$tags[] = $r['name'];
					break;
				}
			}
		}
		return $tags ?: ['키워드 없음'];
	}
}
