<?php

namespace Rhymix\Modules\Moonster_Payroll\Models;

use Rhymix\Framework\DB as RxDB;
use Rhymix\Framework\Security;

/**
 * 읽은 값 DB 보관 (원본 엑셀은 저장 뒤 바로 지움)
 *  - moonster_payroll_file   : 사업장 × 귀속월 1줄 (사이트 전체 공용. 같은 사업장·귀속월을 다시 올리면 새 값으로 바꿈)
 *  - moonster_payroll_person : 사람마다 1줄 (근로·사업·기타·일용)
 *      cells      : 업로드 원본 한 줄을 칸 이름과 함께 전부 (개인정보 칸은 빈칸으로 두고)
 *      secret_enc : 개인정보 칸(주민번호·주소·전화)만 모아 사이트 키로 암호화
 *  - moonster_payroll_dict   : 분류 관리 (수집 단어 / 메모 키워드 / 수당 항목), 고친 사람·시각
 *  - moonster_payroll_log    : 기록 (분류 고침, DB와 다른 엑셀 받기, 시트 마감 표시·되돌리기)
 *  - moonster_payroll_gauth  : 회원별 구글 계정 연결 (갱신 토큰 암호화)
 */
class Db
{
	public const TABLES = ['moonster_payroll_file', 'moonster_payroll_person', 'moonster_payroll_dict', 'moonster_payroll_log', 'moonster_payroll_gauth'];

	/** 급여 자료 DB 파일이 연결돼 있는지 (0.18.0~ 급여 자료는 라이믹스 DB가 아니라 DB 파일에) */
	public static function tablesReady(): bool
	{
		return Store::ready();
	}

	/** 라이믹스 DB 쪽: 구글 계정 연결 표만 (회원 계정에 딸린 것이라 사이트에 둠) */
	public static function rxReady(): bool
	{
		return RxDB::getInstance()->isTableExists('moonster_payroll_gauth');
	}

	public static function createTables(): string
	{
		$db = RxDB::getInstance();
		if (!$db->isTableExists('moonster_payroll_gauth'))
		{
			$result = $db->createTable(\RX_BASEDIR . 'modules/moonster_payroll/schemas/moonster_payroll_gauth.xml');
			return $result->toBool() ? '' : (string)$result->getMessage();
		}
		return '';
	}

	/**
	 * SELECT → 객체 배열 (DB 파일)
	 */
	public static function all(string $sql, array $args = []): array
	{
		$pdo = Store::pdo();
		if (!$pdo)
		{
			return [];
		}
		$st = $pdo->prepare($sql);
		$st->execute(array_values($args));
		$rows = $st->fetchAll(\PDO::FETCH_OBJ);
		$st->closeCursor();
		return $rows ?: [];
	}

	public static function one(string $sql, array $args = []): ?object
	{
		$rows = self::all($sql, $args);
		return $rows ? $rows[0] : null;
	}

	/**
	 * INSERT·UPDATE·DELETE (DB 파일)
	 * @throws \Exception
	 */
	public static function exec(string $sql, array $args = []): void
	{
		$pdo = Store::pdo();
		if (!$pdo)
		{
			throw new \Exception(Store::error() ?: 'DB 파일이 연결되지 않았어요');
		}
		try
		{
			$st = $pdo->prepare($sql);
			$st->execute(array_values($args));
			$st->closeCursor();
		}
		catch (\PDOException $e)
		{
			throw new \Exception('DB 오류: ' . $e->getMessage());
		}
	}

	/* 라이믹스 DB (구글 연결 표 전용) */
	public static function rxAll(string $sql, array $args = []): array
	{
		$stmt = RxDB::getInstance()->query($sql, $args);
		if (!$stmt)
		{
			return [];
		}
		$rows = $stmt->fetchAll(\PDO::FETCH_OBJ);
		$stmt->closeCursor();
		return $rows ?: [];
	}

	public static function rxOne(string $sql, array $args = []): ?object
	{
		$rows = self::rxAll($sql, $args);
		return $rows ? $rows[0] : null;
	}

	public static function rxExec(string $sql, array $args = []): void
	{
		$db = RxDB::getInstance();
		$stmt = $db->query($sql, $args);
		if (!$stmt)
		{
			throw new \Exception('DB 오류: ' . $db->getError()->getMessage());
		}
		$stmt->closeCursor();
	}

	protected static function _need(): void
	{
		if (!self::tablesReady())
		{
			throw new \Exception('급여 자료 DB 파일이 연결되지 않았어요. 설정 › 저장소에서 연결해 주세요. ' . Store::error());
		}
	}

	public static function getFile(string $bizno, string $attr): ?object
	{
		if (!self::tablesReady())
		{
			return null;
		}
		return self::one('SELECT * FROM moonster_payroll_file WHERE bizno = ? AND attr_ym = ? ORDER BY regdate DESC', [$bizno, $attr]);
	}

	/**
	 * 개인정보 칸 나누기: [보통 칸, 개인정보 칸]
	 */
	public static function splitSecret(array $cells): array
	{
		$plain = [];
		$secret = [];
		foreach ($cells as $k => $v)
		{
			if (Analyzer::isSecretHead((string)$k) && (string)$v !== '')
			{
				$secret[$k] = (string)$v;
				$plain[$k] = '';
			}
			else
			{
				$plain[$k] = (string)$v;
			}
		}
		return [$plain, $secret];
	}

	/**
	 * 파일 하나 저장 (같은 사업장·귀속월이 있으면 누가 올렸든 지우고 새로)
	 * @return int file_srl
	 */
	public static function saveFile(int $member_srl, string $bizno, string $attr, string $company, string $filename, array $analysis, ?int $expectedFile = null): int
	{
		self::_need();
		$db = Store::pdo();
		$db->beginTransaction();
		try
		{
			if ($expectedFile !== null && (int)(self::getFile($bizno, $attr)->file_srl ?? 0) !== $expectedFile)
			{
				throw new \RuntimeException('저장 자료가 바뀌었어요. 다시 확인해 주세요.');
			}
			self::deleteFile($bizno, $attr);
			$file_srl = Store::seq();
			$people = 0;
			$pay = $ded = $net = 0;
			$counts = [];
			foreach ($analysis['tabs'] ?? [] as $type => $tab)
			{
				$counts[] = $type . ':' . (int)$tab['count'];
				foreach ($tab['people'] ?? [] as $p)
				{
					$rrn = preg_replace('/[^0-9]/', '', (string)($p['rrn_full'] ?? ''));
					$cells = (array)($p['cells'] ?? []);
					[$plain, $secret] = self::splitSecret($cells);
					$items = $p;
					unset($items['rrn_full'], $items['rrn'], $items['cells']);
					$teams = isset($analysis['teams_response']);
					self::exec('INSERT INTO moonster_payroll_person (person_srl, file_srl, income_type, row_no, emp_code, name, rrn_enc, rrn_mask, dept, `rank`, pay, ded, net, tax, attr_raw, paid_raw, items, cells, secret_enc) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
						Store::seq(), $file_srl, (string)$type, (int)($p['row'] ?? 0),
						$teams ? '' : mb_substr((string)($p['code'] ?? ''), 0, 40), $teams ? '' : mb_substr((string)($p['name'] ?? ''), 0, 100),
						$teams ? '' : Store::seal($rrn), $teams ? '' : (string)($p['rrn'] ?? ''),
						mb_substr((string)($p['dept'] ?? ''), 0, 100), mb_substr((string)($p['rank'] ?? ''), 0, 100),
						(int)($p['pay'] ?? 0), (int)($p['ded'] ?? 0), (int)($p['net'] ?? 0), (int)($p['tax'] ?? 0),
						mb_substr((string)($p['attr'] ?? ''), 0, 20), mb_substr((string)($p['paid'] ?? ''), 0, 20),
						$teams ? '{}' : json_encode($items, JSON_UNESCAPED_UNICODE),
						$teams ? '{}' : json_encode($plain, JSON_UNESCAPED_UNICODE),
						!$teams && $secret ? Store::seal(json_encode($secret, JSON_UNESCAPED_UNICODE)) : '',
					]);
					$people++;
					$pay += (int)($p['pay'] ?? 0);
					$ded += (int)($p['ded'] ?? 0);
					$net += (int)($p['net'] ?? 0);
				}
			}
			$me = \Context::get('logged_info');
			self::exec('INSERT INTO moonster_payroll_file (file_srl, member_srl, bizno, attr_ym, company, filename, tab_counts, meta, people, pay_total, ded_total, net_total, regdate, source, nick) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
				$file_srl, $member_srl, $bizno, $attr, mb_substr($company, 0, 200), mb_substr($filename, 0, 250),
				implode(',', $counts), json_encode(self::_meta($analysis), JSON_UNESCAPED_UNICODE),
				$people, $pay, $ded, $net, date('YmdHis'), (string)($analysis['source'] ?? 'excel'), mb_substr((string)($me->nick_name ?? ''), 0, 80),
			]);
			$db->commit();
			return $file_srl;
		}
		catch (\Throwable $e)
		{
			$db->rollBack();
			throw $e instanceof \Exception ? $e : new \Exception($e->getMessage());
		}
	}

	/**
	 * 분석 결과에서 사람 목록만 뺀 것 (탭 이름·머리글·경고 등)
	 */
	protected static function _meta(array $analysis): array
	{
		if (isset($analysis['teams_response']))
		{
			return [
				'teams_payload' => Store::seal(json_encode($analysis['teams_response'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
				'snapshot_incomplete' => !empty($analysis['snapshot_incomplete']),
			];
		}
		foreach ($analysis['tabs'] ?? [] as $k => $tab)
		{
			$analysis['tabs'][$k]['people'] = [];
		}
		return $analysis;
	}

	/**
	 * 귀속월들의 저장 목록: [귀속월 => [사업자번호 => 파일 줄]]
	 */
	public static function filesByAttr(array $attrs): array
	{
		$list = [];
		foreach ($attrs as $a)
		{
			$list[$a] = [];
		}
		if (!$attrs || !self::tablesReady())
		{
			return $list;
		}
		$in = implode(',', array_fill(0, count($attrs), '?'));
		foreach (self::all('SELECT file_srl, member_srl, bizno, attr_ym, company, filename, tab_counts, people, pay_total, regdate FROM moonster_payroll_file WHERE attr_ym IN (' . $in . ') ORDER BY regdate', array_values($attrs)) as $f)
		{
			$list[(string)$f->attr_ym][(string)$f->bizno] = $f;
		}
		return $list;
	}

	/**
	 * 사람별 줄 (cells 에 개인정보 칸을 풀어 다시 넣음, rrn_full = 주민번호 전체)
	 */
	public static function persons(int $file_srl): array
	{
		$file = self::all('SELECT attr_ym, source, meta FROM moonster_payroll_file WHERE file_srl = ?', [$file_srl])[0] ?? null;
		$meta = $file && $file->source === 'teams' ? json_decode((string)$file->meta, true) : null;
		if (!empty($meta['teams_payload']))
		{
			$response = json_decode(Store::open($meta['teams_payload']), true, 512, JSON_THROW_ON_ERROR);
			$attr = (string)$file->attr_ym;
			$analysis = Teams::analysis($response['data'], $attr, '');
			return array_merge(...array_column($analysis['tabs'], 'people'));
		}
		$list = [];
		foreach (self::all('SELECT * FROM moonster_payroll_person WHERE file_srl = ? ORDER BY income_type, row_no, person_srl', [$file_srl]) as $row)
		{
			$p = json_decode((string)$row->items, true) ?: [];
			$cells = json_decode((string)($row->cells ?? ''), true) ?: [];
			if (!empty($row->secret_enc))
			{
				$sec = json_decode(Store::open((string)$row->secret_enc), true);
				foreach (is_array($sec) ? $sec : [] as $k => $v)
				{
					$cells[$k] = $v;
				}
			}
			$p['cells'] = $cells;
			$p['type'] = (string)$row->income_type;
			$p['name'] = (string)$row->name;
			$p['rrn'] = (string)$row->rrn_mask;
			$p['rrn_full'] = self::rrn((string)$row->rrn_enc);
			$p['pay'] = (int)$row->pay;
			$p['ded'] = (int)$row->ded;
			$p['net'] = (int)$row->net;
			$list[] = $p;
		}
		return $list;
	}

	/**
	 * 귀속월 하나의 주민번호 → 사업장 목록 (사업장 정하기 추천용, 요청 안에서만 씀)
	 * @return array [주민번호 13자리 => [사업자번호 => 업체명]]
	 */
	public static function rrnIndex(string $attr): array
	{
		static $cache = [];
		if (isset($cache[$attr]))
		{
			return $cache[$attr];
		}
		$map = [];
		if (self::tablesReady())
		{
			foreach (self::all("SELECT file_srl, bizno, company FROM moonster_payroll_file WHERE source = 'teams' AND attr_ym = ?", [$attr]) as $file)
			{
				foreach (self::persons((int)$file->file_srl) as $person)
				{
					$rrn = preg_replace('/[^0-9]/', '', (string)($person['rrn_full'] ?? ''));
					if (strlen($rrn) === 13)
					{
						$map[$rrn][(string)$file->bizno] = (string)$file->company;
					}
				}
			}
			foreach (self::all('SELECT p.rrn_enc, f.bizno, f.company FROM moonster_payroll_person p JOIN moonster_payroll_file f ON f.file_srl = p.file_srl WHERE f.attr_ym = ?', [$attr]) as $row)
			{
				$rrn = preg_replace('/[^0-9]/', '', self::rrn((string)$row->rrn_enc));
				if (strlen($rrn) === 13)
				{
					$map[$rrn][(string)$row->bizno] = (string)$row->company;
				}
			}
		}
		return $cache[$attr] = $map;
	}

	/**
	 * 이미 저장된 자료 요약 (덮어쓰기 확인용): 언제·누가·소득별 인원
	 */
	public static function fileInfo(string $bizno, string $attr): ?array
	{
		$f = self::getFile($bizno, $attr);
		if (!$f)
		{
			return null;
		}
		$nick = (string)($f->nick ?? '');
		if ($nick === '' && (int)$f->member_srl && class_exists('MemberModel'))
		{
			$m = \MemberModel::getMemberInfoByMemberSrl((int)$f->member_srl);
			$nick = (string)($m->nick_name ?? '');
		}
		$counts = [];
		foreach (explode(',', (string)$f->tab_counts) as $kv)
		{
			[$k, $v] = array_pad(explode(':', $kv, 2), 2, '0');
			if ((int)$v > 0)
			{
				$counts[$k] = (int)$v;
			}
		}
		return ['file_srl' => (int)$f->file_srl, 'source' => (string)$f->source, 'at' => (string)$f->regdate, 'nick' => $nick, 'company' => (string)$f->company, 'filename' => (string)$f->filename, 'counts' => $counts];
	}

	/**
	 * 귀속월 옮기기 (옮길 귀속월에 같은 사업장이 있으면 그것을 지움)
	 */
	public static function moveFile(string $bizno, string $from, string $to): void
	{
		$f = self::getFile($bizno, $from);
		if (!$f)
		{
			throw new \Exception('저장된 자료를 찾지 못했습니다.');
		}
		self::deleteFile($bizno, $to);
		self::exec('UPDATE moonster_payroll_file SET attr_ym = ?, regdate = ? WHERE file_srl = ?', [$to, date('YmdHis'), (int)$f->file_srl]);
	}

	public static function deleteFile(string $bizno, string $attr): void
	{
		if (!self::tablesReady())
		{
			return;
		}
		foreach (self::all('SELECT file_srl FROM moonster_payroll_file WHERE bizno = ? AND attr_ym = ?', [$bizno, $attr]) as $f)
		{
			self::exec('DELETE FROM moonster_payroll_person WHERE file_srl = ?', [(int)$f->file_srl]);
			self::exec('DELETE FROM moonster_payroll_file WHERE file_srl = ?', [(int)$f->file_srl]);
		}
	}

	/**
	 * 암호화된 주민번호 풀기 (이 사이트 키로 잠근 것만 풀림)
	 */
	public static function rrn(string $enc): string
	{
		if ($enc === '')
		{
			return '';
		}
		return Store::open($enc);
	}

	/**
	 * 기록 남기기
	 */
	public static function log(string $action, string $bizno, array $detail): void
	{
		$me = \Context::get('logged_info');
		try
		{
			self::exec('INSERT INTO moonster_payroll_log (log_srl, member_srl, nick, action, bizno, detail, regdate) VALUES (?, ?, ?, ?, ?, ?, ?)', [
				Store::seq(), (int)($me->member_srl ?? 0), mb_substr((string)($me->nick_name ?? ''), 0, 80),
				$action, substr($bizno, 0, 10), json_encode($detail, JSON_UNESCAPED_UNICODE), date('YmdHis'),
			]);
		}
		catch (\Exception $e)
		{
			// 기록 실패로 작업을 막지 않음
		}
	}

	/**
	 * 저장 기록: 저장 한 번(한 요청) = 한 줄. 같은 요청 안에서 저장할 때마다 그 줄의 목록에 더함
	 * item: [bizno, company, attr, how(new|replace), filename]
	 */
	protected static $batch = null;

	public static function batchLog(string $source, array $item, string $run = ''): void
	{
		try
		{
			$run = preg_match('/^[a-f0-9]{32}$/D', $run) ? $run : '';
			if ($run !== '')
			{
				$member = (int)(\Context::get('logged_info')->member_srl ?? 0);
				$old = self::all('SELECT log_srl, detail FROM moonster_payroll_log WHERE action = ? AND member_srl = ? AND bizno = ? ORDER BY log_srl DESC LIMIT 1', ['save_batch', $member, $run])[0] ?? null;
				if ($old)
				{
					self::$batch = ['srl' => (int)$old->log_srl, 'detail' => json_decode($old->detail, true)];
				}
			}
			if (self::$batch === null)
			{
				$me = \Context::get('logged_info');
				self::$batch = ['srl' => Store::seq(), 'detail' => ['source' => $source, 'items' => []]];
				self::exec('INSERT INTO moonster_payroll_log (log_srl, member_srl, nick, action, bizno, detail, regdate) VALUES (?, ?, ?, ?, ?, ?, ?)', [
					self::$batch['srl'], (int)($me->member_srl ?? 0), mb_substr((string)($me->nick_name ?? ''), 0, 80), 'save_batch', $run, '{}', date('YmdHis'),
				]);
			}
			self::$batch['detail']['items'][] = $item;
			self::exec('UPDATE moonster_payroll_log SET detail = ? WHERE log_srl = ?', [json_encode(self::$batch['detail'], JSON_UNESCAPED_UNICODE), self::$batch['srl']]);
		}
		catch (\Exception $e)
		{
			// 기록 실패로 작업을 막지 않음
		}
	}

	/**
	 * 저장 기록 목록 (0.17 의 사업장별 'save' 줄도 한 줄짜리로 같이 보임)
	 */
	public static function saveLogs(int $limit): array
	{
		$out = [];
		foreach (self::all("SELECT * FROM moonster_payroll_log WHERE action IN ('save_batch', 'save') ORDER BY log_srl DESC LIMIT " . max(1, $limit)) as $l)
		{
			$d = json_decode((string)$l->detail, true) ?: [];
			if ($l->action === 'save')
			{
				$d = ['source' => 'excel', 'items' => [['bizno' => (string)$l->bizno, 'company' => (string)($d['company'] ?? ''), 'attr' => (string)($d['attr'] ?? ''), 'how' => '', 'filename' => (string)($d['filename'] ?? '')]]];
			}
			$out[] = ['at' => (string)$l->regdate, 'nick' => (string)$l->nick, 'source' => (string)($d['source'] ?? 'excel'), 'items' => array_values((array)($d['items'] ?? []))];
		}
		return $out;
	}

	/**
	 * 0.18.0 저장 자료: 귀속월들의 사업장 × 소득 묶음
	 * @return array [귀속월 => [사업자번호 => ['company','source','regdate','nick','types' => [소득 => ['n','pay','tax']]]]]
	 */
	public static function savedAgg(array $attrs): array
	{
		$out = [];
		if (!$attrs || !self::tablesReady())
		{
			return $out;
		}
		$in = implode(',', array_fill(0, count($attrs), '?'));
		$sql = 'SELECT f.file_srl, f.bizno, f.attr_ym, f.company, f.source, f.regdate, f.nick, p.income_type, COUNT(p.person_srl) AS n, SUM(p.pay) AS pay, SUM(p.tax) AS tax'
			. ' FROM moonster_payroll_file f LEFT JOIN moonster_payroll_person p ON p.file_srl = f.file_srl'
			. ' WHERE f.attr_ym IN (' . $in . ') GROUP BY f.file_srl, p.income_type ORDER BY f.regdate';
		foreach (self::all($sql, array_values($attrs)) as $r)
		{
			$a = (string)$r->attr_ym;
			$b = (string)$r->bizno;
			if (!isset($out[$a][$b]) || $out[$a][$b]['file_srl'] !== (int)$r->file_srl)
			{
				$out[$a][$b] = ['file_srl' => (int)$r->file_srl, 'company' => (string)$r->company, 'source' => (string)($r->source ?? 'excel'), 'regdate' => (string)$r->regdate, 'nick' => (string)($r->nick ?? ''), 'types' => []];
			}
			if ((string)$r->income_type !== '')
			{
				$out[$a][$b]['types'][(string)$r->income_type] = ['n' => (int)$r->n, 'pay' => (int)$r->pay, 'tax' => (int)$r->tax];
			}
		}
		return $out;
	}

	public static function logs(string $action = '', string $bizno = '', int $limit = 50): array
	{
		if (!self::tablesReady())
		{
			return [];
		}
		$where = [];
		$args = [];
		if ($action !== '')
		{
			$where[] = 'action = ?';
			$args[] = $action;
		}
		if ($bizno !== '')
		{
			$where[] = 'bizno = ?';
			$args[] = $bizno;
		}
		return self::all('SELECT * FROM moonster_payroll_log' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY log_srl DESC LIMIT ' . max(1, $limit), $args);
	}
}
