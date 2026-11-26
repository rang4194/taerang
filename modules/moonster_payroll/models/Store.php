<?php

namespace Rhymix\Modules\Moonster_Payroll\Models;

use Rhymix\Framework\DB as RxDB;
use Rhymix\Framework\Security;

/**
 * 급여 자료 DB 파일 (0.18.0~)
 *  - 급여·분류 관리·저장 기록·팀스 설정을 이 PC의 SQLite 파일 하나에 담음 (예: C:\급여자료\급여자료.db)
 *  - 모듈과 라이믹스 DB에는 급여 정보가 없음 (라이믹스에는 회원 계정·구글 연결·DB 파일 위치만)
 *  - 파일 하나만 옮기면 되도록 저널은 기본(DELETE) 방식 · 한 번에 한 PC에서만 쓰기
 *  - 팀스 원본과 엑셀 개인정보는 사이트 키로 암호화
 */
class Store
{
	public const APP = 'moonster_payroll';
	public const SCHEMA = 3;

	protected static $pdo = null;
	protected static $error = '';

	/** 설정에 저장된 DB 파일 위치 */
	public static function path(): string
	{
		$config = \ModuleModel::getModuleConfig('moonster_payroll') ?: new \stdClass;
		return trim((string)($config->db_path ?? ''));
	}

	public static function error(): string
	{
		return self::$error;
	}

	public static function driverReady(): bool
	{
		return class_exists('PDO') && in_array('sqlite', \PDO::getAvailableDrivers(), true);
	}

	/** 연결돼 있고 우리 DB 파일이면 true */
	public static function ready(): bool
	{
		return self::pdo() !== null;
	}

	public static function pdo(): ?\PDO
	{
		if (self::$pdo !== null)
		{
			return self::$pdo;
		}
		$path = self::path();
		if ($path === '' || !self::driverReady() || !is_file($path))
		{
			self::$error = $path === '' ? 'DB 파일이 연결되지 않았어요' : (!self::driverReady() ? 'PHP에 SQLite(pdo_sqlite)가 꺼져 있어요' : 'DB 파일이 없어요: ' . $path);
			return null;
		}
		try
		{
			$pdo = self::_open($path);
			if (!self::_isOurs($pdo))
			{
				self::$error = '급여 자료 DB 파일이 아니에요: ' . $path;
				return null;
			}
			self::_migrate($pdo);
			return self::$pdo = $pdo;
		}
		catch (\Throwable $e)
		{
			self::$error = 'DB 파일을 열지 못했어요: ' . $e->getMessage();
			return null;
		}
	}

	protected static function _open(string $path): \PDO
	{
		$pdo = new \PDO('sqlite:' . $path, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_OBJ]);
		$pdo->exec('PRAGMA busy_timeout = 5000');
		$pdo->exec('PRAGMA journal_mode = DELETE');
		$pdo->exec('PRAGMA foreign_keys = OFF');
		return $pdo;
	}

	protected static function _isOurs(\PDO $pdo): bool
	{
		try
		{
			$r = $pdo->query("SELECT value FROM meta WHERE name = 'app'")->fetch();
			return $r && $r->value === self::APP;
		}
		catch (\Throwable $e)
		{
			return false;
		}
	}

	public static function protectedDirectory(): string
	{
		return rtrim(\RX_BASEDIR, '/\\') . '/files/moonster_payroll_db';
	}

	public static function defaultPath(): string
	{
		return PHP_OS_FAMILY === 'Windows' ? 'C:\\급여자료\\급여자료.db' : self::protectedDirectory() . '/payroll.db';
	}

	/** 없는 경로는 가장 가까운 기존 상위 폴더의 실제 경로부터 확인 */
	private static function pathKey(string $path, bool $resolve = true): string
	{
		$path = str_replace('\\', '/', $path);
		if ($resolve)
		{
			$tail = [];
			$parent = $path;
			while (($real = realpath($parent)) === false)
			{
				$next = dirname($parent);
				if ($next === $parent)
				{
					break;
				}
				array_unshift($tail, basename($parent));
				$parent = $next;
			}
			if ($real !== false)
			{
				$path = rtrim(str_replace('\\', '/', $real), '/') . '/' . implode('/', $tail);
			}
		}
		$prefix = str_starts_with($path, '//') ? '//' : (str_starts_with($path, '/') ? '/' : '');
		$parts = [];
		foreach (explode('/', $path) as $part)
		{
			if ($part === '' || $part === '.')
			{
				continue;
			}
			if ($part === '..' && $parts && end($parts) !== '..' && !str_ends_with(end($parts), ':'))
			{
				array_pop($parts);
			}
			else
			{
				$parts[] = $part;
			}
		}
		$key = $prefix . implode('/', $parts);
		return PHP_OS_FAMILY === 'Windows' ? strtolower($key) : $key;
	}

	private static function usesProtectedDirectory(string $path): bool
	{
		$dir = dirname(str_replace('\\', '/', $path));
		$protected = self::protectedDirectory();
		$expected = rtrim(self::pathKey(\RX_BASEDIR), '/') . '/files/moonster_payroll_db';
		return self::pathKey($dir, false) === self::pathKey($protected, false)
			&& self::pathKey($dir) === $expected;
	}

	/** .db만 허용. 사이트 안에서는 정해진 보호 폴더 바로 아래에만 저장 */
	public static function checkPath(string $path): string
	{
		$path = trim($path);
		if ($path === '')
		{
			return 'DB 파일 위치를 적어 주세요';
		}
		$unix = str_replace('\\', '/', $path);
		$withoutDrive = preg_replace('~^[a-z]:/~i', '', $unix);
		if (!preg_match('/\.db$/iD', $path) || preg_match('~[\x00-\x1f:]~', $withoutDrive))
		{
			return '파일 이름은 .db 로 끝나야 해요 (예: ' . self::defaultPath() . ')';
		}
		$dir = dirname($unix);
		$actual = self::pathKey($path);
		if (self::usesProtectedDirectory($path))
		{
			if (!in_array('..', explode('/', $dir), true) && !is_link($path)
				&& $actual === self::pathKey($dir) . '/' . self::pathKey(basename($unix), false))
			{
				return '';
			}
			return '보호 폴더에서는 바로 아래의 .db 파일만 연결할 수 있어요.';
		}
		$web = rtrim(self::pathKey(\RX_BASEDIR), '/') . '/';
		$nominalWeb = rtrim(self::pathKey(\RX_BASEDIR, false), '/') . '/';
		$actualDir = self::pathKey($dir) . '/';
		if (str_starts_with($actual, $web) || str_starts_with($actualDir, $web)
			|| str_starts_with(self::pathKey($path, false), $nominalWeb)
			|| preg_match('~(?:htdocs|public_html)~i', $unix))
		{
			return '사이트 폴더 안에는 둘 수 없어요(잠근 보호 폴더 files/moonster_payroll_db만 예외). 예: ' . self::defaultPath();
		}
		return '';
	}

	private static function mkdirError(string $dir): string
	{
		return '폴더를 만들지 못했어요: ' . $dir . "\n웹 서버라면 위치를 " . self::protectedDirectory() . '/payroll.db 로 적어 보세요';
	}

	private static function prepareProtectedDirectory(string $path): string
	{
		if (!self::usesProtectedDirectory($path))
		{
			return '';
		}
		$dir = self::protectedDirectory();
		if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir))
		{
			return self::mkdirError($dir);
		}
		if ($error = self::checkPath($path))
		{
			return $error;
		}
		$files = [
			'.htaccess' => "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n",
			'index.html' => '',
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><security><authorization><clear /><add accessType=\"Deny\" users=\"*\" /></authorization></security></system.webServer></configuration>\n",
		];
		foreach ($files as $name => $contents)
		{
			$file = $dir . '/' . $name;
			if (is_link($file) || (file_exists($file) && !is_file($file))
				|| (@file_get_contents($file) !== $contents && @file_put_contents($file, $contents, LOCK_EX) !== strlen($contents)))
			{
				return '보호 폴더의 웹 접근 차단 파일을 준비하지 못했어요: ' . $name;
			}
		}
		return '';
	}

	/** 빈 DB 새로 만들기 */
	public static function create(string $path): string
	{
		if ($err = self::checkPath($path))
		{
			return $err;
		}
		if (!self::driverReady())
		{
			return 'PHP에 SQLite(pdo_sqlite)가 꺼져 있어요. php.ini 에서 extension=pdo_sqlite 앞의 ; 를 지우고 Apache를 다시 켜 주세요';
		}
		if (file_exists($path))
		{
			return '그 위치에 이미 파일이 있어요. [받은 DB 파일 연결하기]로 연결하거나 다른 이름을 적어 주세요';
		}
		if ($err = self::prepareProtectedDirectory($path))
		{
			return $err;
		}
		$dir = dirname($path);
		if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir))
		{
			return self::mkdirError($dir);
		}
		try
		{
			$pdo = self::_open($path);
			$pdo->exec('CREATE TABLE IF NOT EXISTS meta (name TEXT PRIMARY KEY, value TEXT)');
			$st = $pdo->prepare('INSERT OR REPLACE INTO meta (name, value) VALUES (?, ?)');
			$st->execute(['app', self::APP]);
			$st->execute(['created', date('YmdHis')]);
			$st->execute(['schema', '0']);
			self::_migrate($pdo);
			$pdo = null;
		}
		catch (\Throwable $e)
		{
			@unlink($path);
			return 'DB 파일을 만들지 못했어요: ' . $e->getMessage();
		}
		return self::_remember($path, true);
	}

	/** 받은 DB 파일 연결하기 (또는 위치 바꾸기) */
	public static function connect(string $path): string
	{
		if ($err = self::checkPath($path))
		{
			return $err;
		}
		if ($err = self::prepareProtectedDirectory($path))
		{
			return $err;
		}
		if (!is_file($path))
		{
			return '그 위치에 파일이 없어요: ' . $path;
		}
		try
		{
			$pdo = self::_open($path);
			if (!self::_isOurs($pdo))
			{
				return '급여 자료 DB 파일이 아니에요 (이 모듈이 만든 .db 파일만 연결돼요)';
			}
			self::_migrate($pdo);
			$pdo = null;
		}
		catch (\Throwable $e)
		{
			return 'DB 파일을 열지 못했어요: ' . $e->getMessage();
		}
		return self::_remember($path, false);
	}

	public static function disconnect(): void
	{
		self::_remember('', false);
	}

	protected static function _remember(string $path, bool $seed): string
	{
		$config = \ModuleModel::getModuleConfig('moonster_payroll') ?: new \stdClass;
		$config->db_path = $path;
		$out = getController('module')->insertModuleConfig('moonster_payroll', $config);
		if (!$out->toBool())
		{
			return '설정을 저장하지 못했어요: ' . $out->getMessage();
		}
		self::$pdo = null;
		if ($seed && self::ready())
		{
			Dict::seed();
		}
		return '';
	}

	/**
	 * 표 만들기·고치기 (meta.schema 숫자로 차례대로)
	 */
	protected static function _migrate(\PDO $pdo): void
	{
		$v = (int)($pdo->query("SELECT value FROM meta WHERE name = 'schema'")->fetch()->value ?? 0);
		if ($v >= self::SCHEMA)
		{
			return;
		}
		$pdo->beginTransaction();
		if ($v < 1)
		{
			$pdo->exec('CREATE TABLE IF NOT EXISTS seq (id INTEGER PRIMARY KEY AUTOINCREMENT, at TEXT)');
			$pdo->exec('CREATE TABLE IF NOT EXISTS moonster_payroll_file (file_srl INTEGER PRIMARY KEY, member_srl INTEGER NOT NULL DEFAULT 0, bizno TEXT NOT NULL, attr_ym TEXT NOT NULL, company TEXT, filename TEXT, tab_counts TEXT, people INTEGER NOT NULL DEFAULT 0, pay_total INTEGER NOT NULL DEFAULT 0, ded_total INTEGER NOT NULL DEFAULT 0, net_total INTEGER NOT NULL DEFAULT 0, meta TEXT, regdate TEXT NOT NULL, source TEXT NOT NULL DEFAULT \'excel\', nick TEXT)');
			$pdo->exec('CREATE INDEX IF NOT EXISTS idx_file_biz_attr ON moonster_payroll_file (bizno, attr_ym)');
			$pdo->exec('CREATE INDEX IF NOT EXISTS idx_file_attr ON moonster_payroll_file (attr_ym)');
			$pdo->exec('CREATE TABLE IF NOT EXISTS moonster_payroll_person (person_srl INTEGER PRIMARY KEY, file_srl INTEGER NOT NULL, income_type TEXT NOT NULL, row_no INTEGER NOT NULL DEFAULT 0, emp_code TEXT, name TEXT, rrn_enc TEXT, rrn_mask TEXT, dept TEXT, `rank` TEXT, pay INTEGER NOT NULL DEFAULT 0, ded INTEGER NOT NULL DEFAULT 0, net INTEGER NOT NULL DEFAULT 0, tax INTEGER NOT NULL DEFAULT 0, attr_raw TEXT, paid_raw TEXT, items TEXT, cells TEXT, secret_enc TEXT)');
			$pdo->exec('CREATE INDEX IF NOT EXISTS idx_person_file ON moonster_payroll_person (file_srl)');
			$pdo->exec('CREATE TABLE IF NOT EXISTS moonster_payroll_dict (dict_srl INTEGER PRIMARY KEY, kind TEXT NOT NULL, name TEXT NOT NULL, value TEXT, tags TEXT, inc TEXT NOT NULL DEFAULT \'N\', words TEXT, list_order INTEGER NOT NULL DEFAULT 0, member_srl INTEGER NOT NULL DEFAULT 0, nick TEXT, updated TEXT NOT NULL)');
			$pdo->exec('CREATE INDEX IF NOT EXISTS idx_dict_kind ON moonster_payroll_dict (kind)');
			$pdo->exec('CREATE TABLE IF NOT EXISTS moonster_payroll_log (log_srl INTEGER PRIMARY KEY, member_srl INTEGER NOT NULL DEFAULT 0, nick TEXT, action TEXT NOT NULL, bizno TEXT, detail TEXT, regdate TEXT NOT NULL)');
			$pdo->exec('CREATE INDEX IF NOT EXISTS idx_log_action ON moonster_payroll_log (action, log_srl)');
			$pdo->exec('CREATE TABLE IF NOT EXISTS setting (name TEXT PRIMARY KEY, value TEXT, updated TEXT)');
		}
		if ($v < 2)
		{
			// 팀스에서 가져와 반영 전 기다리는 자료 (반영하거나 하루 지나면 지움)
			$pdo->exec('CREATE TABLE IF NOT EXISTS teams_tmp (tkey TEXT PRIMARY KEY, member_srl INTEGER NOT NULL DEFAULT 0, bizno TEXT, attr_ym TEXT, company TEXT, data TEXT, regdate TEXT NOT NULL)');
		}
		if ($v < 3)
		{
			$pdo->exec("ALTER TABLE moonster_payroll_dict ADD COLUMN bizno TEXT NOT NULL DEFAULT ''");
			$pdo->exec("DELETE FROM moonster_payroll_dict WHERE kind = 'allow' AND name IN ('연장근로', '연장근로수당', '야간근로', '야간근로수당', '보육수당', '연구활동비')");
			$put = $pdo->prepare("INSERT INTO moonster_payroll_dict (dict_srl, kind, name, value, inc, updated) SELECT (SELECT COALESCE(MAX(dict_srl), 0)+1 FROM moonster_payroll_dict), 'allow', ?, ?, 'N', ? WHERE NOT EXISTS (SELECT 1 FROM moonster_payroll_dict WHERE kind='allow' AND name=?)");
			$update = $pdo->prepare("UPDATE moonster_payroll_dict SET value=?, inc='N' WHERE kind='allow' AND bizno='' AND name=?");
			if ($v > 0)
			{
				foreach (Dict::DEFAULTS['allow'] as [$name, $value])
				{
					$put->execute([$name, $value, date('YmdHis'), $name]);
					$update->execute([$value, $name]);
				}
				$pdo->exec("INSERT INTO seq (id) SELECT MAX(dict_srl) FROM moonster_payroll_dict HAVING MAX(dict_srl) > (SELECT COALESCE(MAX(id),0) FROM seq)");
			}
		}
		$pdo->prepare("INSERT OR REPLACE INTO meta (name, value) VALUES ('schema', ?)")->execute([(string)self::SCHEMA]);
		$pdo->commit();
	}

	/** 새 번호 (DB 파일 안에서만 이어짐 → PC를 옮겨도 겹치지 않음) */
	public static function seq(): int
	{
		$pdo = self::pdo();
		$pdo->exec("INSERT INTO seq (at) VALUES ('" . date('YmdHis') . "')");
		return (int)$pdo->lastInsertId();
	}

	/* ── 설정 값 (팀스 토큰 등) ── */
	public static function getSetting(string $name, string $default = ''): string
	{
		$pdo = self::pdo();
		if (!$pdo)
		{
			return $default;
		}
		$st = $pdo->prepare('SELECT value FROM setting WHERE name = ?');
		$st->execute([$name]);
		$r = $st->fetch();
		return $r ? (string)$r->value : $default;
	}

	public static function setSetting(string $name, string $value): void
	{
		$pdo = self::pdo();
		if (!$pdo)
		{
			throw new \Exception(self::$error ?: 'DB 파일이 연결되지 않았어요');
		}
		$pdo->prepare('INSERT OR REPLACE INTO setting (name, value, updated) VALUES (?, ?, ?)')->execute([$name, $value, date('YmdHis')]);
	}

	/* ── 상태·백업 ── */
	public static function info(): array
	{
		$path = self::path();
		$out = ['path' => $path, 'ok' => false, 'error' => '', 'size' => 0, 'files' => 0, 'biz' => 0, 'attrs' => 0, 'created' => '', 'backup' => null, 'driver' => self::driverReady(), 'old' => self::oldCount()];
		$out['default_path'] = self::defaultPath();
		$out['web_host'] = PHP_OS_FAMILY !== 'Windows';
		$out['protected_dir'] = $path !== '' && self::usesProtectedDirectory($path);
		$htaccess = self::protectedDirectory() . '/.htaccess';
		$out['htaccess'] = $out['protected_dir'] && is_file($htaccess) && !is_link($htaccess);
		$pdo = self::pdo();
		if (!$pdo)
		{
			$out['error'] = $path === '' ? '' : self::$error;
			return $out;
		}
		$out['ok'] = true;
		$out['size'] = (int)@filesize($path);
		$r = $pdo->query('SELECT COUNT(*) AS n, COUNT(DISTINCT bizno) AS b, COUNT(DISTINCT attr_ym) AS a FROM moonster_payroll_file')->fetch();
		$out['files'] = (int)$r->n;
		$out['biz'] = (int)$r->b;
		$out['attrs'] = (int)$r->a;
		$out['created'] = (string)($pdo->query("SELECT value FROM meta WHERE name = 'created'")->fetch()->value ?? '');
		$b = self::getSetting('last_backup');
		$out['backup'] = $b !== '' ? json_decode($b, true) : null;
		return $out;
	}

	/**
	 * 기본 백업은 "백업" 하위 폴더, 웹 보호 폴더의 백업은 그 폴더 바로 아래에 둠.
	 */
	public static function backup(): array
	{
		$pdo = self::pdo();
		if (!$pdo)
		{
			throw new \Exception(self::$error ?: 'DB 파일이 연결되지 않았어요');
		}
		$path = self::path();
		$protected = self::usesProtectedDirectory($path);
		if ($protected && ($error = self::prepareProtectedDirectory($path)))
		{
			throw new \Exception($error);
		}
		$dir = $protected ? dirname($path) : dirname($path) . DIRECTORY_SEPARATOR . '백업';
		if (!is_dir($dir) && !@mkdir($dir, 0700, true))
		{
			throw new \Exception('백업 폴더를 만들지 못했어요: ' . $dir);
		}
		$to = $dir . DIRECTORY_SEPARATOR . preg_replace('/\.db$/i', '', basename($path)) . ($protected ? '_backup_' : '_') . date('Ymd_Hi') . '.db';
		if (file_exists($to))
		{
			$to = preg_replace('/\.db$/', '_' . date('s') . '.db', $to);
		}
		$st = $pdo->prepare('VACUUM INTO ?');
		$st->execute([$to]);
		$info = ['at' => date('Y-m-d H:i'), 'path' => $to];
		self::setSetting('last_backup', json_encode($info, JSON_UNESCAPED_UNICODE));
		return $info;
	}

	/* ── 0.17 이전 자료 (라이믹스 DB 표) 옮기기 ── */
	public static function oldCount(): int
	{
		try
		{
			$db = RxDB::getInstance();
			if (!$db->isTableExists('moonster_payroll_file'))
			{
				return 0;
			}
			$stmt = $db->query('SELECT COUNT(*) AS n FROM moonster_payroll_file');
			$r = $stmt ? $stmt->fetch(\PDO::FETCH_OBJ) : null;
			return $r ? (int)$r->n : 0;
		}
		catch (\Throwable $e)
		{
			return 0;
		}
	}

	/**
	 * 라이믹스 DB 의 예전 표 → DB 파일로 복사 (사이트 키로 잠근 주민번호는 풀어서 담음)
	 * 같은 사업장·귀속월이 DB 파일에 이미 있으면 건너뜀. 예전 표는 지우지 않음 (확인 뒤 직접 정리)
	 * @return array [files, people, dict, logs, skipped]
	 */
	public static function importOld(): array
	{
		$pdo = self::pdo();
		if (!$pdo)
		{
			throw new \Exception(self::$error ?: 'DB 파일이 연결되지 않았어요');
		}
		$db = RxDB::getInstance();
		$q = function (string $sql, array $args = []) use ($db) {
			$st = $db->query($sql, $args);
			$rows = $st ? $st->fetchAll(\PDO::FETCH_OBJ) : [];
			if ($st) $st->closeCursor();
			return $rows ?: [];
		};
		$out = ['files' => 0, 'people' => 0, 'dict' => 0, 'logs' => 0, 'skipped' => 0];
		$pdo->beginTransaction();
		try
		{
			foreach ($q('SELECT * FROM moonster_payroll_file ORDER BY file_srl') as $f)
			{
				$has = $pdo->prepare('SELECT file_srl FROM moonster_payroll_file WHERE bizno = ? AND attr_ym = ?');
				$has->execute([$f->bizno, $f->attr_ym]);
				if ($has->fetch())
				{
					$out['skipped']++;
					continue;
				}
				$new = self::seq();
				$pdo->prepare('INSERT INTO moonster_payroll_file (file_srl, member_srl, bizno, attr_ym, company, filename, tab_counts, people, pay_total, ded_total, net_total, meta, regdate, source) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
					->execute([$new, (int)$f->member_srl, $f->bizno, $f->attr_ym, $f->company, $f->filename, $f->tab_counts, (int)$f->people, (int)$f->pay_total, (int)$f->ded_total, (int)$f->net_total, $f->meta, $f->regdate, 'excel']);
				foreach ($q('SELECT * FROM moonster_payroll_person WHERE file_srl = ? ORDER BY person_srl', [(int)$f->file_srl]) as $p)
				{
					$pdo->prepare('INSERT INTO moonster_payroll_person (person_srl, file_srl, income_type, row_no, emp_code, name, rrn_enc, rrn_mask, dept, `rank`, pay, ded, net, tax, attr_raw, paid_raw, items, cells, secret_enc) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
						->execute([self::seq(), $new, $p->income_type, (int)$p->row_no, $p->emp_code, $p->name, self::plain((string)$p->rrn_enc), $p->rrn_mask, $p->dept, $p->rank, (int)$p->pay, (int)$p->ded, (int)$p->net, (int)$p->tax, $p->attr_raw, $p->paid_raw, $p->items, $p->cells, self::plain((string)($p->secret_enc ?? ''))]);
					$out['people']++;
				}
				$out['files']++;
			}
			// 분류 관리: DB 파일 쪽이 기본값뿐이면 예전 것으로 바꿈
			foreach (['word', 'memo', 'allow'] as $kind)
			{
				$old = $q('SELECT * FROM moonster_payroll_dict WHERE kind = ? ORDER BY list_order, dict_srl', [$kind]);
				$mine = $pdo->prepare('SELECT COUNT(*) AS n FROM moonster_payroll_dict WHERE kind = ? AND member_srl > 0');
				$mine->execute([$kind]);
				if (!$old || (int)$mine->fetch()->n > 0)
				{
					continue;
				}
				if ($kind === 'allow')
				{
					$defaults = array_column(Dict::DEFAULTS['allow'], 1, 0);
					$removed = ['연장근로', '연장근로수당', '야간근로', '야간근로수당', '보육수당', '연구활동비'];
					$old = array_filter($old, static function ($row) use ($removed) { return !in_array($row->name, $removed, true); });
					foreach ($old as $row)
					{
						$row->value = $defaults[$row->name] ?? $row->value;
						$row->inc = 'N';
					}
					foreach (array_diff_key($defaults, array_column($old, 'value', 'name')) as $name => $value)
					{
						$old[] = (object)['kind' => 'allow', 'name' => $name, 'value' => $value, 'tags' => '', 'inc' => 'N', 'words' => '', 'list_order' => count($old), 'member_srl' => 0, 'nick' => '', 'updated' => date('YmdHis')];
					}
				}
				$pdo->prepare("DELETE FROM moonster_payroll_dict WHERE kind = ? AND bizno = ''")->execute([$kind]);
				foreach ($old as $d)
				{
					$pdo->prepare('INSERT INTO moonster_payroll_dict (dict_srl, kind, name, value, tags, inc, words, list_order, member_srl, nick, updated) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
						->execute([self::seq(), $d->kind, $d->name, $d->value, $d->tags, $d->inc, $d->words, (int)$d->list_order, (int)$d->member_srl, $d->nick, $d->updated]);
					$out['dict']++;
				}
			}
			foreach ($q('SELECT * FROM moonster_payroll_log ORDER BY log_srl') as $l)
			{
				$pdo->prepare('INSERT INTO moonster_payroll_log (log_srl, member_srl, nick, action, bizno, detail, regdate) VALUES (?, ?, ?, ?, ?, ?, ?)')
					->execute([self::seq(), (int)$l->member_srl, $l->nick, $l->action, $l->bizno, $l->detail, $l->regdate]);
				$out['logs']++;
			}
			$pdo->commit();
		}
		catch (\Throwable $e)
		{
			$pdo->rollBack();
			throw new \Exception('옮기다 멈췄어요 (DB 파일은 그대로): ' . $e->getMessage());
		}
		return $out;
	}

	/* ── 개인정보 보호: 새 자료는 암호화하고 이전 p: 값도 읽음 ── */
	public static function seal(string $value): string
	{
		return $value === '' ? '' : Security::encrypt($value);
	}

	public static function plain(string $stored): string
	{
		if ($stored === '')
		{
			return '';
		}
		if (strpos($stored, 'p:') === 0)
		{
			return 'p:' . substr($stored, 2);
		}
		$dec = Security::decrypt($stored);
		return $dec === false || $dec === null ? '' : 'p:' . $dec;
	}

	public static function open(string $stored): string
	{
		if ($stored === '')
		{
			return '';
		}
		if (strpos($stored, 'p:') === 0)
		{
			return substr($stored, 2);
		}
		$dec = Security::decrypt($stored);
		return $dec === false || $dec === null ? '' : (string)$dec;
	}
}
