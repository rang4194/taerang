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

	public static function tablesReady(): bool
	{
		$db = RxDB::getInstance();
		foreach (self::TABLES as $t)
		{
			if (!$db->isTableExists($t))
			{
				return false;
			}
		}
		return $db->isColumnExists('moonster_payroll_file', 'meta') && $db->isColumnExists('moonster_payroll_person', 'cells') && $db->isColumnExists('moonster_payroll_person', 'secret_enc');
	}

	public static function createTables(): void
	{
		$db = RxDB::getInstance();
		foreach (self::TABLES as $t)
		{
			if (!$db->isTableExists($t))
			{
				$db->createTable(\RX_BASEDIR . 'modules/moonster_payroll/schemas/' . $t . '.xml');
			}
		}
		if (!$db->isColumnExists('moonster_payroll_file', 'meta'))
		{
			$db->addColumn('moonster_payroll_file', 'meta', 'bigtext');
		}
		if (!$db->isColumnExists('moonster_payroll_person', 'cells'))
		{
			$db->addColumn('moonster_payroll_person', 'cells', 'bigtext');
		}
		if (!$db->isColumnExists('moonster_payroll_person', 'secret_enc'))
		{
			$db->addColumn('moonster_payroll_person', 'secret_enc', 'text');
		}
		Dict::seed();
	}

	/**
	 * SELECT → 객체 배열
	 */
	public static function all(string $sql, array $args = []): array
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

	public static function one(string $sql, array $args = []): ?object
	{
		$rows = self::all($sql, $args);
		return $rows ? $rows[0] : null;
	}

	/**
	 * INSERT·UPDATE·DELETE
	 * @throws \Exception
	 */
	public static function exec(string $sql, array $args = []): void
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
			throw new \Exception('DB 표가 준비되지 않았습니다. 관리자 페이지 › 설치된 모듈에서 이 모듈 [업데이트]를 눌러 주세요.');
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
	public static function saveFile(int $member_srl, string $bizno, string $attr, string $company, string $filename, array $analysis): int
	{
		self::_need();
		$db = RxDB::getInstance();
		$db->beginTransaction();
		try
		{
			self::deleteFile($bizno, $attr);
			$file_srl = (int)getNextSequence();
			$people = 0;
			$pay = $ded = $net = 0;
			$counts = [];
			foreach ($analysis['tabs'] ?? [] as $type => $tab)
			{
				$counts[] = $type . ':' . (int)$tab['count'];
				foreach ($tab['people'] ?? [] as $p)
				{
					$rrn = preg_replace('/[^0-9]/', '', (string)($p['rrn_full'] ?? ''));
					[$plain, $secret] = self::splitSecret((array)($p['cells'] ?? []));
					$items = $p;
					unset($items['rrn_full'], $items['rrn'], $items['cells']);
					self::exec('INSERT INTO moonster_payroll_person (person_srl, file_srl, income_type, row_no, emp_code, name, rrn_enc, rrn_mask, dept, `rank`, pay, ded, net, tax, attr_raw, paid_raw, items, cells, secret_enc) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
						(int)getNextSequence(), $file_srl, (string)$type, (int)($p['row'] ?? 0),
						mb_substr((string)($p['code'] ?? ''), 0, 40), mb_substr((string)($p['name'] ?? ''), 0, 100),
						$rrn !== '' ? Security::encrypt($rrn) : '', (string)($p['rrn'] ?? ''),
						mb_substr((string)($p['dept'] ?? ''), 0, 100), mb_substr((string)($p['rank'] ?? ''), 0, 100),
						(int)($p['pay'] ?? 0), (int)($p['ded'] ?? 0), (int)($p['net'] ?? 0), (int)($p['tax'] ?? 0),
						mb_substr((string)($p['attr'] ?? ''), 0, 20), mb_substr((string)($p['paid'] ?? ''), 0, 20),
						json_encode($items, JSON_UNESCAPED_UNICODE),
						json_encode($plain, JSON_UNESCAPED_UNICODE),
						$secret ? Security::encrypt(json_encode($secret, JSON_UNESCAPED_UNICODE)) : '',
					]);
					$people++;
					$pay += (int)($p['pay'] ?? 0);
					$ded += (int)($p['ded'] ?? 0);
					$net += (int)($p['net'] ?? 0);
				}
			}
			self::exec('INSERT INTO moonster_payroll_file (file_srl, member_srl, bizno, attr_ym, company, filename, tab_counts, meta, people, pay_total, ded_total, net_total, regdate) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
				$file_srl, $member_srl, $bizno, $attr, mb_substr($company, 0, 200), mb_substr($filename, 0, 250),
				implode(',', $counts), json_encode(self::_meta($analysis), JSON_UNESCAPED_UNICODE),
				$people, $pay, $ded, $net, date('YmdHis'),
			]);
			$db->commit();
			return $file_srl;
		}
		catch (\Throwable $e)
		{
			$db->rollback();
			throw $e instanceof \Exception ? $e : new \Exception($e->getMessage());
		}
	}

	/**
	 * 분석 결과에서 사람 목록만 뺀 것 (탭 이름·머리글·경고 등)
	 */
	protected static function _meta(array $analysis): array
	{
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
		$list = [];
		foreach (self::all('SELECT * FROM moonster_payroll_person WHERE file_srl = ? ORDER BY income_type, row_no, person_srl', [$file_srl]) as $row)
		{
			$p = json_decode((string)$row->items, true) ?: [];
			$cells = json_decode((string)($row->cells ?? ''), true) ?: [];
			if (!empty($row->secret_enc))
			{
				$sec = json_decode((string)Security::decrypt((string)$row->secret_enc), true);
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
		$nick = '';
		if ((int)$f->member_srl)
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
		return ['at' => (string)$f->regdate, 'nick' => $nick, 'company' => (string)$f->company, 'filename' => (string)$f->filename, 'counts' => $counts];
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
		$v = Security::decrypt($enc);
		return is_string($v) ? $v : '';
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
				(int)getNextSequence(), (int)($me->member_srl ?? 0), mb_substr((string)($me->nick_name ?? ''), 0, 80),
				$action, substr($bizno, 0, 10), json_encode($detail, JSON_UNESCAPED_UNICODE), date('YmdHis'),
			]);
		}
		catch (\Exception $e)
		{
			// 기록 실패로 작업을 막지 않음
		}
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
