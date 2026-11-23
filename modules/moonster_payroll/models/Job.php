<?php

namespace Rhymix\Modules\Moonster_Payroll\Models;

/**
 * 작업 1건 = 로그인한 회원 1명의 작업 폴더 1개 (DB 를 쓰지 않음)
 *
 * files/moonster_payroll/<m회원번호_해시>/
 *   state.json   신고월·사업장 목록(DB 값 요약)·사업장 정하기 대기 파일 목록
 *   pending/     사업장을 아직 안 정한 업로드 파일 (정하면 DB 저장 후 지움)
 *
 * 폴더는 .htaccess 로 웹 접근을 막고(아파치), 마지막 작업 후 KEEP_HOURS 시간이 지나면 지운다.
 * 급여·주민번호가 들어 있는 파일이라 오래 두지 않는다.
 */
class Job
{
	public const KEEP_HOURS = 24;

	/**
	 * 작업 기록(신고월 화면 상태·사업장 정하기 대기 파일) 자동 삭제 시간. 설정 항목은 없앰 → 24시간 고정
	 */
	public static function keepHours(): int
	{
		return self::KEEP_HOURS;
	}
	public const MAX_FILE_SIZE = 10 * 1024 * 1024;
	public const MAX_FILES = 100;

	protected $dir;
	public $state;
	/** @var int 회원 번호 (귀속월 보관함 위치) */
	protected $member_srl = 0;

	public static function root(): string
	{
		return \RX_BASEDIR . 'files/moonster_payroll/';
	}

	/**
	 * 저장 폴더 + 웹 접근 차단 파일 만들기
	 */
	public static function protectRoot(): void
	{
		$root = self::root();
		if (!is_dir($root))
		{
			@mkdir($root, 0755, true);
		}
		if (!file_exists($root . '.htaccess'))
		{
			@file_put_contents($root . '.htaccess', "# moonster_payroll: 급여 파일 보관 폴더, 웹에서 열지 못하게 막음\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n");
		}
		if (!file_exists($root . 'index.html'))
		{
			@file_put_contents($root . 'index.html', '');
		}
	}

	public static function isProtected(): bool
	{
		return file_exists(self::root() . '.htaccess');
	}

	/**
	 * 회원별 폴더 이름: 번호만으로 짐작하지 못하게 사이트 비밀키로 만든 해시를 붙인다
	 */
	protected static function _dirName(int $member_srl, string $ym_report): string
	{
		$secret = (string)(\Rhymix\Framework\Config::get('crypto.authentication_key') ?: \RX_BASEDIR);
		return 'm' . $member_srl . '_' . $ym_report . '_' . substr(hash_hmac('sha256', 'moonster_payroll:' . $member_srl . ':' . $ym_report, $secret), 0, 20);
	}

	/**
	 * 작업 = 회원 1명 × 신고월 1개 (신고월을 바꾸면 따로 보관)
	 */
	public static function load(int $member_srl, string $ym_report): self
	{
		self::protectRoot();
		$job = new self();
		$job->member_srl = $member_srl;
		$job->dir = self::root() . self::_dirName($member_srl, $ym_report) . '/';
		$job->state = self::_emptyState();
		$job->state['ym_report'] = $ym_report;
		if (is_file($job->dir . 'state.json'))
		{
			$data = json_decode((string)file_get_contents($job->dir . 'state.json'), true);
			if (is_array($data))
			{
				$job->state = array_merge($job->state, $data);
			}
		}
		$job->_migrate();
		return $job;
	}

	/**
	 * 0.3.x 이하: 키가 '사업자번호-귀속월' → 사업자번호로 (같은 사업장이 둘이면 나중에 올린 것)
	 */
	protected function _migrate(): void
	{
		$changed = false;
		foreach ($this->state['businesses'] as $key => $b)
		{
			if (strpos((string)$key, '-') === false)
			{
				continue;
			}
			$new = self::key($b['bizno']);
			$old_path = $this->srcPath((string)$key);
			unset($this->state['businesses'][$key]);
			$cur = $this->state['businesses'][$new] ?? null;
			if ($cur && ($cur['uploaded'] ?? 0) >= ($b['uploaded'] ?? 0))
			{
				@unlink($old_path);
				continue;
			}
			@rename($old_path, $this->srcPath($new));
			$b['key'] = $new;
			$b['attrs'] = $b['attrs'] ?? [$b['attr']];
			$this->state['businesses'][$new] = $b;
			$changed = true;
		}
	}

	protected static function _emptyState(): array
	{
		return [
			'ym_report' => '',
			'businesses' => [],
			'pending' => [],
			'updated' => 0,
		];
	}

	public function exists(): bool
	{
		return !empty($this->state['businesses']);
	}

	public function dir(string $sub = ''): string
	{
		$path = $this->dir . $sub;
		if ($sub !== '' && substr($sub, -1) === '/' && !is_dir($path))
		{
			@mkdir($path, 0755, true);
		}
		return $path;
	}

	public function save(): void
	{
		if (!is_dir($this->dir))
		{
			@mkdir($this->dir, 0755, true);
		}
		$this->state['updated'] = time();
		file_put_contents($this->dir . 'state.json', json_encode($this->state, JSON_UNESCAPED_UNICODE), LOCK_EX);
	}

	/**
	 * KEEP_HOURS 지난 작업 폴더 모두 지우기 (요청 때마다 가볍게 실행)
	 */
	public static function cleanup(): int
	{
		$root = self::root();
		if (!is_dir($root))
		{
			return 0;
		}
		$count = 0;
		$limit = time() - self::keepHours() * 3600;
		foreach (glob($root . 'm*', GLOB_ONLYDIR) ?: [] as $dir)
		{
			$state = $dir . '/state.json';
			$mtime = is_file($state) ? filemtime($state) : filemtime($dir);
			if ($mtime < $limit)
			{
				self::_removeDir($dir . '/');
				$count++;
			}
		}
		return $count;
	}

	public static function countJobs(): int
	{
		return count(glob(self::root() . 'm*', GLOB_ONLYDIR) ?: []);
	}

	protected static function _removeDir(string $dir): void
	{
		if (!is_dir($dir))
		{
			return;
		}
		$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($it as $f)
		{
			$f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
		}
		@rmdir($dir);
	}

	/**
	 * 올린 파일 1개 검사 (크기·확장자·xlsx 인지)
	 */
	public static function checkUpload(array $file): ?string
	{
		if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK)
		{
			return '올리지 못함 (오류 ' . (int)($file['error'] ?? 0) . ')';
		}
		if (!is_uploaded_file($file['tmp_name']))
		{
			return '올린 파일이 아님';
		}
		if ($file['size'] > self::MAX_FILE_SIZE)
		{
			return '10MB 넘음';
		}
		if (!preg_match('/\.xlsx$/i', $file['name']))
		{
			return '.xlsx 아님';
		}
		$fh = fopen($file['tmp_name'], 'rb');
		$magic = $fh ? fread($fh, 4) : '';
		$fh && fclose($fh);
		if ($magic !== "PK\x03\x04")
		{
			return 'xlsx 형식 아님';
		}
		return null;
	}

	/**
	 * 사업장 키 = 사업자번호 (taxntalk 파일에 귀속 구분이 없어 사업장당 파일 1개)
	 */
	public static function key(string $bizno, string $attr = ''): string
	{
		$k = preg_replace('/[^0-9]/', '', $bizno);
		$a = preg_replace('/[^0-9]/', '', $attr);
		return $a !== '' ? $k . '_' . $a : $k;
	}

	/*
	 * ── 귀속월 보관 (DB) ──
	 * 올린 엑셀은 읽어서 값만 DB 에 '회원 × 사업장 × 귀속월' 로 저장하고 원본은 바로 지운다 (models/Db.php).
	 * 같은 사업장·같은 귀속월이면 새 값으로 바꾸고, 귀속월이 다르면 따로 둔다.
	 * 신고월 작업(state.json 의 businesses)은 DB 에서 그 신고월 귀속월 자료를 가져다 쓴다 (키 = 사업자번호_귀속월).
	 */

	/**
	 * 귀속월 목록 (DB): [사업자번호 => ['filename','company','uploaded']]
	 */
	public function storeIndex(string $attr): array
	{
		return Db::listFiles($this->member_srl, $attr);
	}

	/**
	 * 올린 파일 읽어 DB 저장 → 원본(임시 파일) 바로 지움
	 */
	public function storePut(string $tmp_path, string $orig_name, string $bizno, string $company, string $attr): void
	{
		$bizno = self::key($bizno);
		try
		{
			Db::saveFile($this->member_srl, $bizno, $attr, $company, $orig_name, Analyzer::analyze($tmp_path, [$attr], $attr));
		}
		finally
		{
			@unlink($tmp_path);
		}
	}

	public function storeRemove(string $attr, string $bizno): void
	{
		Db::deleteFile($this->member_srl, self::key($bizno), $attr);
	}

	/**
	 * 귀속월 옮기기 (옮길 귀속월에 같은 사업장이 있으면 바꿈)
	 */
	public function storeMove(string $from, string $to, string $bizno): void
	{
		Db::moveFile($this->member_srl, self::key($bizno), $from, $to);
	}

	/**
	 * 주민번호 원문은 작업 기록에 남기지 않음 (DB 에는 암호화)
	 */
	public static function stripRrn(array $analysis): array
	{
		foreach ($analysis['tabs'] ?? [] as $k => $tab)
		{
			foreach ($tab['people'] ?? [] as $i => $p)
			{
				unset($analysis['tabs'][$k]['people'][$i]['rrn_full']);
			}
		}
		return $analysis;
	}

	/**
	 * 사업장 분석 결과: DB 자료면 DB 에서, 옛 작업이면 원본 파일에서
	 */
	public function analysisFor(string $key): ?array
	{
		$b = $this->state['businesses'][$key] ?? null;
		if (!$b)
		{
			return null;
		}
		if (!empty($b['store_attr']))
		{
			return Db::analysis($this->member_srl, $b['bizno'], $b['store_attr'], (string)$b['pay']);
		}
		return Analyzer::analyze($this->srcPath($key), $b['attrs'] ?? [$b['attr']], $b['pay']);
	}

	/**
	 * 신고월 작업에 DB 자료 연결 (사원코드는 새로)
	 */
	public function linkBusiness(string $bizno, string $attr, array $meta, string $pay, bool $in_sheet): void
	{
		$bizno = self::key($bizno);
		$key = self::key($bizno, $attr);
		$analysis = Db::analysis($this->member_srl, $bizno, $attr, $pay);
		if ($analysis === null)
		{
			return;
		}
		$this->state['businesses'][$key] = [
			'key' => $key,
			'bizno' => $bizno,
			'company' => (string)($meta['company'] ?? ''),
			'attrs' => [$attr],
			'attr' => $attr,
			'store_attr' => $attr,
			'pay' => $pay,
			'filename' => (string)($meta['filename'] ?? ''),
			'uploaded' => (int)($meta['uploaded'] ?? time()),
			'in_sheet' => $in_sheet,
			'analysis' => self::stripRrn($analysis),
		];
		uasort($this->state['businesses'], function ($x, $y) { return strcmp($x['company'] . $x['key'], $y['company'] . $y['key']); });
	}

	/**
	 * 사업장 파일 추가 (같은 사업자번호·귀속월이 있으면 새 파일로 바꿈)
	 *
	 * @param array $parsed ['bizno','company'] 파일명에서 읽은 값
	 * @param array $target 시트 대상 줄 (없으면 null): company·ceo 를 시트 값으로
	 */
	public function addBusiness(string $tmp_path, string $orig_name, array $parsed, array $attrs, string $pay, ?array $target = null): array
	{
		$key = self::key($parsed['bizno']);
		$path = $this->srcPath($key);
		$this->dir('src/');
		if (!(is_uploaded_file($tmp_path) ? move_uploaded_file($tmp_path, $path) : rename($tmp_path, $path)) && !copy($tmp_path, $path))
		{
			throw new \Exception('파일을 저장하지 못했습니다.');
		}
		$analysis = Analyzer::analyze($path, $attrs, $pay);
		$this->state['businesses'][$key] = [
			'key' => $key,
			'bizno' => $parsed['bizno'],
			'company' => $parsed['company'],
			'attrs' => array_values($attrs),
			'attr' => (string)(array_values($attrs)[0] ?? $pay),
			'pay' => $pay,
			'filename' => $orig_name,
			'uploaded' => time(),
			'in_sheet' => $target !== null,
			'analysis' => $analysis,
		];
		uasort($this->state['businesses'], function ($x, $y) { return strcmp($x['company'], $y['company']); });
		return $this->state['businesses'][$key];
	}

	public function removeBusiness(string $key): void
	{
		$b = $this->state['businesses'][$key] ?? null;
		if ($b && !empty($b['store_attr']))
		{
			$this->storeRemove($b['store_attr'], $b['bizno']);
		}
		if (empty($b['store_attr']))
		{
			@unlink($this->srcPath($key));
		}
		unset($this->state['businesses'][$key]);
	}

	public function srcPath(string $key): string
	{
		$b = $this->state['businesses'][$key] ?? null;
		if ($b && !empty($b['store_attr']))
		{
			return ''; // 원본은 저장 뒤 바로 지움
		}
		return $this->dir . 'src/' . preg_replace('/[^0-9\-]/', '', $key) . '.xlsx';
	}

	/**
	 * 한꺼번에 올린 파일: 사업장을 고르기 전까지 pending/ 에 둠
	 */
	public function pendingPath(int $n): string
	{
		return $this->dir('pending/') . sprintf('%03d', $n) . '.xlsx';
	}

	public function clearPending(): void
	{
		foreach ($this->state['pending'] as $n => $p)
		{
			@unlink($this->pendingPath((int)$n));
		}
		$this->state['pending'] = [];
	}

	/**
	 * 사업장 1곳 요약 (목록 화면용): 인원·지급·공제·차인·경고 수
	 */
	public static function summary(array $b): array
	{
		$sum = ['people' => 0, 'pay' => 0, 'ded' => 0, 'net' => 0, 'danger' => 0, 'warn' => 0, 'tabs' => []];
		foreach ($b['analysis']['tabs'] as $k => $t)
		{
			$sum['people'] += $t['count'];
			$sum['pay'] += $t['pay'];
			$sum['ded'] += $t['ded'];
			$sum['net'] += $t['net'];
			if ($t['count'])
			{
				$sum['tabs'][] = $t['label'] . ' ' . $t['count'];
			}
			foreach ($t['warnings'] as $w)
			{
				if ($w['level'] === 'danger')
				{
					$sum['danger']++;
				}
				elseif ($w['level'] === 'warn')
				{
					$sum['warn']++;
				}
			}
		}
		return $sum;
	}
}
