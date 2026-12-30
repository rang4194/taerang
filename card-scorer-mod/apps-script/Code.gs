/**
 * '구분' 탭의 조건을 읽어서 '시트1'의 구분 열을 자동으로 채웁니다.
 *
 * 조건 쓰는 법 (카드 이름과 효과 글에서 찾습니다)
 *   중독과 관련된 카드일 것      -> "중독"이 있으면
 *   단도, 표창                   -> 둘 중 하나라도 있으면
 *   방어도 + 뽑                  -> 둘 다 있으면
 *   (비워 두면 구분 이름으로 찾습니다)
 * 여러 구분에 맞으면 "독, 드로우"처럼 모두 적습니다.
 */
/* ───────────── 여기만 고치면 됩니다 ─────────────
 * 고친 뒤 저장(Ctrl+S)하고 시트를 새로고침하면, 이미 있는 선택 기록 탭도 새 모양으로 다시 만들어집니다.
 * 앞으로 자동으로 들어올 기록에도 적용하려면: 배포 > 배포 관리 > 연필 > 버전 '새 버전' > 배포 (주소는 그대로)
 */
// 선택 기록 탭 이름. 쓸 수 있는 말: {PC} {캐릭터} {시간} {승천}
const LOG_TAB_NAME = '{PC} {캐릭터} {시간}';
// true: 선택 하나당 한 줄로 내 선택과 최선만 비교 / false: 모든 선택지를 한 줄씩
const LOG_RESULT_ONLY = true;
// 한 줄 비교에서 보일 열과 순서
const RESULT_COLUMNS = [
  '챕터', '번째', '위치', '종류', '내 선택', '최선', '최선과 차이', '승률변화', '현재 승률', '고른 뒤 승률', '최선 승률', '체력', '골드', '덱', '효과',
];
// 묶어서 접어 둘 열. 제목 위의 + 를 누르면 펼쳐집니다.
const FOLD_COLUMNS = ['승률변화', '현재 승률', '고른 뒤 승률', '최선 승률', '체력', '골드', '덱'];
// 모든 선택지를 볼 때의 열과 순서. 필요 없는 것은 지우고, 순서는 바꿔도 됩니다.
const LOG_COLUMNS = [
  '번호', '챕터', '번째', '위치', '종류', '선택지', '승률변화', '최선', '내 선택', '최선과 차이',
  '현재 승률', '고른 뒤 승률', 'AI가 고를 비율', '체력', '골드', '덱',
  // 더 쓸 수 있는 열: '고른 쪽', '구분', '효과', '최대 체력', '유물 수', '승천'
];
// 오른쪽에 챕터별 합계를 붙일지 (true / false)
const LOG_CHAPTER_SUMMARY = true;
// 열쇠 없이 보낸 선택 기록도 내 시트에 받을지. 받아도 남이 내 기록이나 다른 탭을 고칠 수는 없습니다. (true / false)
const SHARE_LOG = false;
// 열쇠 없이 받는 판의 최대 개수
const SHARE_LIMIT = 1000;
/* ──────────────────────────────────────────── */
const RAW_SHEET = '_선택기록 원본';
const CARD_SHEET = '시트1';
const RULE_SHEET = '구분';
const HEADER_ROW = 2;
// 보조 모드(sheet-link.txt)와 같은 값이어야 합니다. 다른 사람에게 보여주지 마세요.
const KEY = '여기에-열쇠-값';

function onOpen() {
  SpreadsheetApp.getUi().createMenu('슬더스2').addItem('구분 다시 채우기', 'fillKinds').addItem('선택 기록 모두 다시 만들기', 'rebuildAllLogs').addItem('기록 이름 바꾸기', 'renameSender')
    .addItem('기록 전체 초기화', 'resetRuns').addToUi();
  restoreAiTabs();
  rebuildLogs(false);
}

function onEdit(e) {
  const name = e.range.getSheet().getName();
  if (name === CARD_SHEET || name === RULE_SHEET) fillKinds();
}

function fillKinds() {
  const book = SpreadsheetApp.getActive();
  const sheet = book.getSheetByName(CARD_SHEET);
  const ruleSheet = book.getSheetByName(RULE_SHEET);
  if (!sheet || !ruleSheet) throw new Error(`'${CARD_SHEET}' 또는 '${RULE_SHEET}' 탭이 없습니다.`);

  const count = sheet.getLastRow() - HEADER_ROW;
  if (count < 1) return;
  const header = sheet.getRange(HEADER_ROW, 1, 1, sheet.getLastColumn()).getDisplayValues()[0].map(v => v.trim());
  const nameCol = header.indexOf('카드');
  const textCol = header.indexOf('효과');
  const kindCol = header.indexOf('구분');
  if (nameCol < 0 || textCol < 0 || kindCol < 0) throw new Error(`${HEADER_ROW}행에 카드, 효과, 구분 제목이 필요합니다.`);

  const rules = readRules(ruleSheet.getDataRange().getDisplayValues());
  const rows = sheet.getRange(HEADER_ROW + 1, 1, count, header.length).getDisplayValues();
  const kinds = rows.map(row => {
    if (row[0].trim() === '예시') return [row[kindCol]];
    if (!row[nameCol].trim()) return [''];
    return [kindsOf(row[nameCol] + ' ' + row[textCol], rules)];
  });
  if (kinds.some((kind, i) => kind[0] !== rows[i][kindCol])) {
    sheet.getRange(HEADER_ROW + 1, kindCol + 1, count, 1).setValues(kinds);
  }
}

function readRules(values) {
  const header = values[0].map(v => v.trim());
  const conditionCol = header.indexOf('조건');
  const kindCol = header.indexOf('구분');
  if (conditionCol < 0 || kindCol < 0) throw new Error(`'${RULE_SHEET}' 탭 1행에 조건, 구분 제목이 필요합니다.`);
  return values.slice(1)
    .map(row => ({ kind: row[kindCol].trim(), any: parseCondition(row[conditionCol].trim() || row[kindCol]) }))
    .filter(rule => rule.kind && rule.any.length);
}

/** 조건 글 -> [[모두 있어야 하는 단어들], ...] (바깥 목록은 하나만 맞아도 됨) */
function parseCondition(text) {
  const core = text.trim()
    .replace(/[.。]\s*$/, '')
    .replace(/\s*카드(?:일\s*것|인\s*것|여야\s*함|이면|임|만)?$/, '')
    .replace(/(?:와|과|에|이랑|랑)?\s*관련(?:된|한|\s*있는|이\s*있는)?$/, '')
    .replace(/(?:을|를)?\s*(?:포함(?:된|한|하는|되는)|주는|얻는|쓰는|거는|부여하는)$/, '')
    .replace(/(?:이|가)?\s+(?:있는|들어간|들어가는)$/, '');
  return core.split(/\s*(?:,|\/|\s또는\s|\s혹은\s)\s*/)
    .map(part => part.split('+').map(word => word.replace(/["'“”‘’]/g, '').trim()).filter(String))
    .filter(words => words.length);
}

function kindsOf(text, rules) {
  const found = rules.filter(rule => rule.any.some(words => words.every(word => text.includes(word)))).map(rule => rule.kind);
  return [...new Set(found)].join(', ');
}

/** 배포 주소를 브라우저로 열었을 때 보이는 확인용 글 */
function doGet() {
  return ContentService.createTextOutput('연결 준비됨');
}

/** 보조 모드가 보낸 점수를 시트에 한 번에 적습니다. 1줄째는 KEY, 다음 줄부터 캐릭터/카드/효과/기준/넣은 뒤 (탭으로 구분) */
function doPost(e) {
  const lock = LockService.getScriptLock();
  try {
    const lines = e.postData.contents.split('\n').filter(String);
    const first = lines.shift();
    if (first === 'SHARE') {
      if (!SHARE_LOG) return ContentService.createTextOutput('ERR 이 시트는 공유 기록을 받지 않습니다');
      lock.waitLock(20000);
      return ContentService.createTextOutput('OK ' + saveRuns(lines, true));
    }
    if (KEY === '여기에-열쇠-값') return ContentService.createTextOutput('ERR 앱스크립트의 KEY를 먼저 바꿔 주세요');
    const [mode, key, run] = first.split('\t');
    if (mode === 'DECK' && key === KEY) {
      lock.waitLock(20000);
      return ContentService.createTextOutput('OK ' + writeDeck(lines.map(line => line.split('\t')), run));
    }
    if (mode === 'LOG' && key === KEY) {
      lock.waitLock(20000);
      return ContentService.createTextOutput('OK ' + saveRuns(lines, false));
    }
    if (first !== KEY) return ContentService.createTextOutput('ERR 열쇠 값이 다릅니다');
    lock.waitLock(20000);
    const count = writeScores(lines.map(line => line.split('\t')));
    fillKinds();
    return ContentService.createTextOutput('OK ' + count);
  } catch (error) {
    return ContentService.createTextOutput('ERR ' + error.message);
  } finally {
    lock.releaseLock();
  }
}

/** 열쇠 없이 온 기록은 모양을 확인하고, 함수로 실행될 수 있는 글자를 지우고, 내 기록과 겹치지 않는 판 번호를 붙입니다. */
function checkShared(lines) {
  if (lines.length < 3 || lines.length > 3000) throw new Error('기록의 길이가 맞지 않습니다.');
  const clean = (text, size) => String(text === undefined ? '' : text).replace(/[\u0000-\u001f]/g, ' ').replace(/^[\s=+\-@']+/, '').slice(0, size);
  const run = JSON.parse(lines[0]);
  const pc = clean(run.pc, 30);
  const id = `공유:${pc}:${clean(run.id, 30)}`;
  const names = lines[1].split('\t');
  for (const name of ['no', 'floor', 'kind', 'option', 'base', 'win', 'picked']) if (!names.includes(name)) throw new Error(`기록에 ${name} 값이 없습니다.`);
  const texts = ['kind', 'option', 'by', 'id', 'effect', 'place'];
  const rows = lines.slice(2).map(line => line.split('\t').slice(0, names.length).map((value, i) => {
    if (texts.includes(names[i])) return clean(value, 300);
    if (value === '' && !['no', 'floor'].includes(names[i])) return '';
    if (!/^-?\d{1,6}(\.\d{1,6})?$/.test(value)) throw new Error('숫자가 아닌 값이 있습니다.');
    return value;
  }).join('\t'));
  const raw = SpreadsheetApp.getActive().getSheetByName(RAW_SHEET);
  const known = new Set(raw ? raw.getDataRange().getValues().map(row => String(row[0])).filter(old => old.startsWith('공유:')) : []);
  if (run.ai !== true && !known.has(id) && known.size >= SHARE_LIMIT) throw new Error('공유 기록이 가득 찼습니다.');
  const info = { id, pc, character: clean(run.character, 30), time: clean(run.time, 20), ascension: Number(run.ascension) || 0 };
  if (run.ai === true) info.ai = true;
  if (['승리', '패배', '중단'].includes(run.result)) Object.assign(info, { result: run.result, endFloor: Number(run.endFloor) || 0, endTime: clean(run.endTime, 20) });
  return [JSON.stringify(info), names.join('\t'), ...rows];
}

/** 같은 캐릭터+카드 줄은 고치고, 없는 카드는 아래에 추가합니다. 다른 줄과 다른 열은 그대로 둡니다. */
function writeScores(items) {
  const sheet = SpreadsheetApp.getActive().getSheetByName(CARD_SHEET);
  const header = sheet.getRange(HEADER_ROW, 1, 1, sheet.getLastColumn()).getDisplayValues()[0].map(v => v.trim());
  for (const title of ['기준 승률', '넣은 뒤 승률']) {
    if (!header.includes(title)) {
      header.push(title);
      sheet.getRange(HEADER_ROW, header.length, 1, 1).setValues([[title]]);
    }
  }
  const col = {};
  for (const title of ['캐릭터', '카드', '효과', '승률변화', '기준 승률', '넣은 뒤 승률']) {
    col[title] = header.indexOf(title);
    if (col[title] < 0) throw new Error(`${HEADER_ROW}행에 '${title}' 제목이 필요합니다.`);
  }

  const first = HEADER_ROW + 1;
  const old = Math.max(sheet.getLastRow() - HEADER_ROW, 0);
  const rows = [];
  if (old > 0) {
    const range = sheet.getRange(first, 1, old, header.length);
    const values = range.getValues();
    range.getFormulas().forEach((line, i) => rows.push(line.map((formula, j) => formula || values[i][j])));
  }
  while (rows.length && rows[rows.length - 1].every(v => v === '')) rows.pop();

  const keyOf = (character, card) => character + '\t' + card;
  const at = new Map();
  rows.forEach((row, i) => {
    if (String(row[0]).trim() !== '예시') at.set(keyOf(row[col['캐릭터']], row[col['카드']]), i);
  });
  const letter = index => String.fromCharCode(65 + index);
  for (const [character, card, effect, before, after] of items) {
    let i = at.get(keyOf(character, card));
    if (i === undefined) {
      i = rows.push(header.map(() => '')) - 1;
      at.set(keyOf(character, card), i);
    }
    const scored = before !== '' && after !== '';
    rows[i][col['캐릭터']] = character;
    rows[i][col['카드']] = card;
    rows[i][col['효과']] = effect;
    rows[i][col['기준 승률']] = scored ? Number(before) : '';
    rows[i][col['넣은 뒤 승률']] = scored ? Number(after) : '';
    rows[i][col['승률변화']] = scored ? `=${letter(col['넣은 뒤 승률'])}${first + i}-${letter(col['기준 승률'])}${first + i}` : '';
  }
  if (!rows.length) return 0;

  const missing = first + rows.length - 1 - sheet.getMaxRows();
  if (missing > 0) sheet.insertRowsAfter(sheet.getMaxRows(), missing);
  for (const title of Object.keys(col)) {
    const range = sheet.getRange(first, col[title] + 1, rows.length, 1);
    if (title.includes('승률')) range.setNumberFormat('0.00%');
    range.setValues(rows.map(row => [row[col[title]]]));
  }
  return items.length;
}

/** 보조 모드가 보낸 한 판의 기록을 숨긴 원본 탭에 보관하고, 그 판의 탭을 만듭니다. 1줄 판 정보(JSON), 2줄 열 이름, 3줄부터 값 */
function saveLog(lines) {
  if (lines.length < 3) throw new Error('받은 선택 기록이 없습니다.');
  const id = JSON.parse(lines[0]).id;
  const book = SpreadsheetApp.getActive();
  let raw = book.getSheetByName(RAW_SHEET);
  if (!raw) {
    raw = book.insertSheet(RAW_SHEET, book.getNumSheets());
    raw.hideSheet();
  }
  const kept = raw.getDataRange().getValues().filter(row => row[0] !== '' && row[0] !== id);
  const all = [...kept, ...lines.map(line => [id, line])];
  raw.clearContents();
  const missing = all.length - raw.getMaxRows();
  if (missing > 0) raw.insertRowsAfter(raw.getMaxRows(), missing);
  raw.getRange(1, 1, all.length, 2).setNumberFormat('@').setValues(all);
  drawLog(book, lines);
  return lines.length - 2;
}

/** 보관한 원본으로 기록 탭을 다시 만듭니다. all이 아니면 모양이 바뀐 탭만 만듭니다. */
function rebuildLogs(all) {
  const book = SpreadsheetApp.getActive();
  const raw = book.getSheetByName(RAW_SHEET);
  if (!raw) return;
  const runs = new Map();
  for (const [id, line] of raw.getDataRange().getValues()) {
    if (id === '') continue;
    if (!runs.has(id)) runs.set(id, []);
    runs.get(id).push(line);
  }
  const done = new Map(book.getSheets().map(sheet => logNote(sheet)).filter(Boolean).map(note => [note.id, note.look]));
  for (const [id, lines] of runs) if (all || done.get(id) !== logLook()) drawLog(book, lines);
}

function rebuildAllLogs() {
  rebuildLogs(true);
}

/** 설정이 바뀌었는지 알아보는 표시 */
function logLook() {
  return JSON.stringify([5, LOG_TAB_NAME, LOG_RESULT_ONLY, RESULT_COLUMNS, FOLD_COLUMNS, LOG_COLUMNS, LOG_CHAPTER_SUMMARY]);
}

/** 기록 탭은 B1 메모에 판 번호를 적어 둡니다. 메모가 없는 탭은 절대 건드리지 않습니다. */
function logNote(sheet) {
  const notes = sheet.getRange(1, 1, 1, Math.min(2, sheet.getMaxColumns())).getNotes()[0];
  const note = notes.find(text => text.startsWith('선택기록\n'));
  if (!note) return null;
  const [, id, look] = note.split('\n');
  return { id, look };
}

/** 지도 좌표로 챕터가 시작한 층을 찾아 챕터와 그 챕터의 몇 번째 방인지 적습니다. */
function markChapters(items) {
  const starts = new Set([1]);
  for (const item of items) {
    const spot = item.kind === '지도' && item.option.match(/\((\d+), (\d+)\)/);
    if (spot) starts.add(item.floor - spot[2] + 1);
    if (spot) item.option = item.option.replace(/ \(.*/, ''); // '엘리트 (3, 13) (3번째 칸)' -> '엘리트'
  }
  for (const item of items) {
    const start = Math.max(...[...starts].filter(floor => floor <= item.floor));
    item.chapter = start === 1 ? 1 : start < 26 ? 2 : start < 45 ? 3 : 4;
    item.room = item.floor - start + 1;
  }
  // 모드가 위치를 보내지 않은 예전 기록은 바로 전 지도 선택과 선택 종류로 채웁니다.
  const rooms = {};
  const fill = (floor, name) => { if (name && !rooms[floor]) rooms[floor] = name; };
  for (const item of items) fill(item.floor, item.place);
  for (const item of items) if (item.kind === '지도' && item.picked === '1') fill(Number(item.floor) + 1, item.option);
  for (const start of starts) {
    fill(start, '고대의 존재');
    if (start > 1) fill(start - 1, '보스');
  }
  const usual = { '상점': '상인', '휴식': '휴식', '유물 상자': '보물', '이벤트': '미지' };
  for (const item of items) fill(item.floor, usual[item.kind]);
  for (const item of items) item.place = rooms[item.floor] || '';
}

/** 선택 하나를 한 줄로 줄입니다. 같은 층에서는 지도 선택을 맨 뒤에 둡니다. */
function resultRows(items) {
  const choices = new Map();
  for (const item of items) {
    if (!choices.has(item.no)) choices.set(item.no, []);
    choices.get(item.no).push(item);
  }
  const letter = title => {
    const i = RESULT_COLUMNS.indexOf(title);
    return i < 0 ? null : String.fromCharCode(65 + i);
  };
  const [now, after, top] = ['현재 승률', '고른 뒤 승률', '최선 승률'].map(letter);
  const number = value => value === undefined || value === '' ? '' : Number(value);
  return [...choices.values()]
    .sort((a, b) => a[0].floor - b[0].floor || (a[0].kind === '지도') - (b[0].kind === '지도') || a[0].no - b[0].no)
    .map((options, i) => {
      const r = i + 2;
      const mine = options.filter(item => item.picked === '1');
      const first = options[0];
      const scored = options.filter(item => item.win !== '');
      const win = mine.length === 1 ? number(mine[0].win) : '';
      const best = scored.length ? scored.reduce((a, b) => Number(b.win) > Number(a.win) ? b : a) : null;
      const same = best && win !== '' && Number(best.win) === win;
      const cells = {
        '번호': number(first.no),
        '효과': mine.map(item => item.kind === '이벤트' || item.id ? item.effect : '').filter(Boolean).join(' / '),
        '챕터': first.chapter,
        '번째': first.room,
        '위치': first.place,
        '층': number(first.floor),
        '종류': first.kind,
        '내 선택': mine.map(item => item.option).join(', '),
        '최선': best ? (same ? mine[0].option : best.option) : '',
        '최선과 차이': win === '' || !best ? '' : after && top ? `=${after}${r}-${top}${r}` : win - best.win,
        '승률변화': win === '' ? '' : after && now ? `=${after}${r}-${now}${r}` : win - first.base,
        '현재 승률': number(first.base),
        '고른 뒤 승률': win,
        '최선 승률': best ? Number(best.win) : '',
        'AI가 고를 비율': mine.length === 1 ? number(mine[0].share) : '',
        '체력': number(first.hp),
        '골드': number(first.gold),
        '덱': number(first.deck),
      };
      return RESULT_COLUMNS.map(title => {
        if (!(title in cells)) throw new Error(`RESULT_COLUMNS의 '${title}'은 없는 열입니다.`);
        return cells[title];
      });
    });
}

/** 새 판 탭 자리: 'ai…통계' 탭 바로 다음. 통계 탭이 없으면 첫 탭 바로 옆. */
function newRunPlace(book) {
  return Math.max(1, ...book.getSheets().filter(tab => /^ai.*통계( \(\d+\))?$/.test(tab.getName())).map(tab => tab.getIndex()));
}

function drawLog(book, lines) {
  const run = JSON.parse(lines[0]);
  const names = lines[1].split('\t');
  const items = lines.slice(2).map(line => Object.fromEntries(line.split('\t').map((value, i) => [names[i], value])));
  // 끝난 층도 챕터와 번째로 바꾸려고 잠깐 넣었다 뺍니다.
  const end = run.result ? { no: '', floor: run.endFloor, kind: '', option: '', place: '' } : null;
  if (end) items.push(end);
  markChapters(items);
  if (end) items.pop();

  const wanted = LOG_TAB_NAME.replace('{PC}', shownName(run.pc)).replace('{캐릭터}', run.character).replace('{시간}', run.time).replace('{승천}', run.ascension)
    .replace(/[\[\]*?:\/\\]/g, ' ').slice(0, 90);
  let sheet = book.getSheets().find(tab => (logNote(tab) || {}).id === run.id);
  if (!sheet) {
    let name = wanted;
    for (let n = 2; book.getSheetByName(name); n++) name = `${wanted} (${n})`;
    sheet = book.insertSheet(name, newRunPlace(book));
  } else if (sheet.getName() !== wanted && !book.getSheetByName(wanted)) {
    sheet.setName(wanted);
  }

  const col = title => {
    const i = LOG_COLUMNS.indexOf(title);
    return i < 0 ? null : String.fromCharCode(65 + i);
  };
  const range = {};
  items.forEach((item, i) => {
    range[item.no] = range[item.no] || [i + 2, i + 2];
    range[item.no][1] = i + 2;
  });
  const ruleSheet = book.getSheetByName(RULE_SHEET);
  const rules = LOG_COLUMNS.includes('구분') && ruleSheet ? readRules(ruleSheet.getDataRange().getDisplayValues()) : [];
  const best = {};
  for (const item of items) if (item.win !== '') best[item.no] = Math.max(best[item.no] ?? -1, Number(item.win));

  const number = value => value === undefined || value === '' ? '' : Number(value);
  const now = col('현재 승률');
  const after = col('고른 뒤 승률');
  // 승률 열이 보이면 함수로, 숨겼으면 계산한 값으로 적습니다.
  const cells = {
    '번호': item => number(item.no),
    '챕터': item => item.chapter,
    '번째': item => item.room,
    '위치': item => item.place,
    '층': item => number(item.floor),
    '종류': item => item.kind,
    '선택지': item => item.option,
    '구분': item => kindsOf(`${item.option} ${item.effect || ''}`, rules),
    '효과': item => item.effect || '',
    '승률변화': (item, r) => item.win === '' ? '' : now && after ? `=${after}${r}-${now}${r}` : item.win - item.base,
    '최선': (item, r, top) => item.win === '' ? '' : after ? `=IF(${after}${r}=${top},"★","")` : Number(item.win) === best[item.no] ? '★' : '',
    '내 선택': item => item.picked === '1' ? '✔' : '',
    '최선과 차이': (item, r, top) => item.win === '' || item.picked !== '1' ? '' : after ? `=${after}${r}-${top}` : item.win - best[item.no],
    '현재 승률': item => number(item.base),
    '고른 뒤 승률': item => number(item.win),
    'AI가 고를 비율': item => number(item.share),
    '고른 쪽': item => item.by,
    '체력': item => number(item.hp),
    '최대 체력': item => number(item.maxHp),
    '골드': item => number(item.gold),
    '덱': item => number(item.deck),
    '유물 수': item => number(item.relics),
    '승천': () => number(run.ascension),
  };
  for (const title of LOG_COLUMNS) if (!cells[title]) throw new Error(`LOG_COLUMNS의 '${title}'은 없는 열입니다.`);
  const shown = LOG_RESULT_ONLY ? RESULT_COLUMNS : LOG_COLUMNS;
  const rows = LOG_RESULT_ONLY ? resultRows(items) : items.map((item, i) => {
    const [from, to] = range[item.no];
    return LOG_COLUMNS.map(title => cells[title](item, i + 2, `MAX(${after}${from}:${after}${to})`));
  });

  sheet.clearContents();
  sheet.getRange(1, 1, sheet.getMaxRows(), sheet.getMaxColumns()).setNumberFormat('General');
  const width = shown.length;
  const height = Math.max(rows.length + 1, 30);
  const missing = height - sheet.getMaxRows();
  if (missing > 0) sheet.insertRowsAfter(sheet.getMaxRows(), missing);
  const wide = width + 5 - sheet.getMaxColumns();
  if (wide > 0) sheet.insertColumnsAfter(sheet.getMaxColumns(), wide);
  shown.forEach((title, i) => {
    sheet.getRange(2, i + 1, rows.length, 1).setNumberFormat(/승률|차이|비율/.test(title) ? '0.00%' : 'General');
  });
  sheet.getRange(1, 1, rows.length + 1, width).setValues([shown, ...rows]);
  let second = 0;
  let last = 1; // 오른쪽 표에서 다음에 쓸 줄

  if (LOG_CHAPTER_SUMMARY) {
    const chapters = [...new Set(items.map(item => item.chapter))].map(chapter => {
      const here = items.filter(item => item.chapter === chapter);
      const mine = here.filter(item => item.picked === '1');
      const lost = mine.filter(item => item.win !== '').map(item => item.win - best[item.no]);
      return [chapter, new Set(mine.map(item => item.no)).size, number((here.find(item => item.base !== '') || {}).base), lost.length ? lost.reduce((a, b) => a + b, 0) : ''];
    });
    sheet.getRange(2, width + 4, chapters.length, 2).setNumberFormat('0.00%');
    sheet.getRange(1, width + 2, chapters.length + 1, 4).setValues([['챕터', '선택 횟수', '시작 승률', '최선과 차이 합계'], ...chapters]);
    last = chapters.length + 4;
    const kinds = [...new Set(items.map(item => item.kind))].map(kind => {
      const mine = items.filter(item => item.kind === kind && item.picked === '1');
      const lost = mine.filter(item => item.win !== '').map(item => item.win - best[item.no]);
      return [kind, new Set(mine.map(item => item.no)).size, lost.length ? lost.filter(x => x < 0).length : '', lost.length ? lost.reduce((a, b) => a + b, 0) : ''];
    }).filter(row => row[1]).sort((a, b) => (a[3] === '' ? 1 : a[3]) - (b[3] === '' ? 1 : b[3]));
    if (kinds.length) {
      second = chapters.length + 4;
      sheet.getRange(second + 1, width + 5, kinds.length, 1).setNumberFormat('0.00%');
      sheet.getRange(second, width + 2, kinds.length + 1, 4).setValues([['유형', '선택 횟수', '최선 아님', '최선과 차이 합계'], ...kinds]);
      last = second + kinds.length + 3;
    }
  }
  // 판이 끝나면 결과를 적어 마감합니다.
  if (end) {
    sheet.getRange(last + 1, width + 5).setNumberFormat('@');
    sheet.getRange(last, width + 2, 2, 4).setValues([['결과', '끝난 챕터', '끝난 번째', '끝난 시간'], [run.result, end.chapter, end.room, run.endTime]]);
  }
  const changed = (logNote(sheet) || {}).look !== logLook();
  sheet.getRange(1, 1, 1, 2).setNotes([['', `선택기록\n${run.id}\n${logLook()}`]]);
  sheet.setFrozenRows(1);
  tidyLook(sheet, height, width + 5);
  if (second) sheet.getRange(second, width + 2, 1, 4).setFontWeight('bold');
  if (end) sheet.getRange(last, width + 2, 2, 4).setFontWeight('bold');
  try {
    if (changed) foldColumns(sheet, shown);
  } catch (e) {
    console.warn('열 접기 실패: ' + e); // 모양만의 문제라 기록은 그대로 둡니다.
  }
}

/** FOLD_COLUMNS를 묶어서 접습니다. 표 모양이 바뀐 때만 하므로, 펼쳐 둔 것은 새 기록이 와도 그대로입니다. */
function foldColumns(sheet, shown) {
  for (let c = 1; c <= sheet.getMaxColumns(); c++) {
    const depth = sheet.getColumnGroupDepth(c);
    if (depth > 0) sheet.getRange(1, c).expandGroups().shiftColumnGroupDepth(-depth);
  }
  for (let i = 0; i < shown.length; i++) {
    if (!FOLD_COLUMNS.includes(shown[i])) continue;
    const from = i;
    while (FOLD_COLUMNS.includes(shown[i + 1])) i++;
    const block = sheet.getRange(1, from + 1, 1, i - from + 1);
    block.shiftColumnGroupDepth(1);
    block.collapseGroups();
  }
}

/** 가운데 정렬, 굵은 제목 줄, 내용 길이에 맞춘 열 너비 */
function tidyLook(sheet, height, width) {
  sheet.getRange(1, 1, sheet.getMaxRows(), sheet.getMaxColumns()).setHorizontalAlignment('center').setVerticalAlignment('middle')
    .setFontWeight('normal').setWrapStrategy(SpreadsheetApp.WrapStrategy.WRAP);
  sheet.getRange(1, 1, 1, sheet.getMaxColumns()).setFontWeight('bold');
  const pixels = text => [...text].reduce((sum, letter) => sum + (letter > '\u007f' ? 14 : 8), 0);
  const texts = sheet.getRange(1, 1, height, width).getDisplayValues();
  for (let c = 0; c < width; c++) {
    const longest = Math.max(...texts.map(row => pixels(row[c])));
    sheet.setColumnWidth(c + 1, longest ? Math.min(360, Math.max(50, longest + 20)) : 30);
  }
}
/** 고른 판의 덱에 한 장씩 넣어본 결과를 새 탭에 적습니다. 실행할 때마다 탭을 하나 만들고, 있던 탭은 건드리지 않습니다. */
function writeDeck(items, run) {
  if (!items.length) throw new Error('받은 점수가 없습니다.');
  const book = SpreadsheetApp.getActive();
  const ruleSheet = book.getSheetByName(RULE_SHEET);
  const rules = ruleSheet ? readRules(ruleSheet.getDataRange().getDisplayValues()) : [];
  const header = ['', '캐릭터', '카드', '효과', '구분', '승률변화', '기준 승률', '넣은 뒤 승률'];
  const rows = items.map(([character, card, effect, before, after], i) => {
    const scored = before !== '' && after !== '';
    return ['', character, card, effect, kindsOf(card + ' ' + effect, rules),
      scored ? `=H${i + 2}-G${i + 2}` : '', scored ? Number(before) : '', scored ? Number(after) : ''];
  });

  const base = `${items[0][0]} ${run || Utilities.formatDate(new Date(), 'Asia/Seoul', 'yy-MM-dd HH.mm')}`;
  let name = base;
  for (let n = 2; book.getSheetByName(name); n++) name = `${base} (${n})`;
  const sheet = book.insertSheet(name, book.getNumSheets());
  const missing = rows.length + 1 - sheet.getMaxRows();
  if (missing > 0) sheet.insertRowsAfter(sheet.getMaxRows(), missing);
  sheet.getRange(2, 6, rows.length, 3).setNumberFormat('0.00%');
  sheet.getRange(1, 1, rows.length + 1, header.length).setValues([header, ...rows]);
  sheet.setFrozenRows(1);
  return items.length;
}
