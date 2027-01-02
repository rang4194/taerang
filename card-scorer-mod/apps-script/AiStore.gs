/**
 * AI 기록의 보관과, AI 탭과 전투 탭이 함께 쓰는 표 다루기입니다.
 * 받은 판은 먼저 여기 백업에 저장하고, 보이는 탭(AiRuns, AiFights)과 통계(AiStats)는 모두 이 백업에서 만듭니다.
 */
// 숨긴 백업 탭. AI 탭을 지워도 시트를 다시 열거나 새 기록이 오면 여기서 되살립니다.
// 한 판이 한 줄입니다. 1열 판 번호, 2열 통계에 쓸 요약, 3열부터 압축한 기록
const AI_BACKUP = '_AI기록 {탭}';
// 0.4.10까지 모든 캐릭터가 함께 쓰던 백업 탭. 처음 한 번 캐릭터별로 나누고 이름만 바꿔 남겨 둡니다.
const AI_OLD_BACKUP = '_AI기록 원본';
const AI_OLD_DONE = '_AI기록 원본 (나누기 전)';
const AI_CHUNK = 40000;
const AI_ZIPPED = 'gz:';
// 캐릭터마다 보관할 판의 최대 개수
const AI_LIMIT = 1000;

/* ───────────── 백업 ───────────── */

function aiBackupTab(name) {
  return SpreadsheetApp.getActive().getSheetByName(AI_BACKUP.replace('{탭}', name));
}

/** 백업이 있는 AI 탭 이름들 */
function aiNames() {
  const [before, after] = AI_BACKUP.split('{탭}');
  return SpreadsheetApp.getActive().getSheets().map(sheet => sheet.getName())
    .filter(title => title.startsWith(before + AI_TAB.split('{')[0]) && title.endsWith(after)).map(title => title.slice(before.length, title.length - after.length));
}

function zipText(text) {
  const zipped = AI_ZIPPED + Utilities.base64Encode(Utilities.gzip(Utilities.newBlob(text)).getBytes());
  // 되돌려 봐서 다르면 압축하지 않고 그대로 둡니다.
  return unzipText(zipped) === text ? zipped : text;
}

function unzipText(text) {
  if (!text.startsWith(AI_ZIPPED)) return text;
  return Utilities.ungzip(Utilities.newBlob(Utilities.base64Decode(text.slice(AI_ZIPPED.length)), 'application/x-gzip')).getDataAsString();
}

/** 캐릭터의 백업 탭에 저장하고, 저장한 판만 돌려줍니다. 가득 찼으면 새 판은 빼고 이미 있는 판만 고칩니다. */
function backupAiRuns(name, runs) {
  const book = SpreadsheetApp.getActive();
  let sheet = aiBackupTab(name);
  if (!sheet) {
    sheet = addTab(AI_BACKUP.replace('{탭}', name), book.getNumSheets());
    sheet.hideSheet();
  }
  const last = sheet.getLastRow();
  const at = new Map(last ? sheet.getRange(1, 1, last, 1).getValues().map((row, i) => [row[0], i]) : []);
  const saved = [];
  const rows = [];
  for (const lines of runs) {
    const id = JSON.parse(lines[0]).id;
    if (!at.has(id)) {
      if (at.size >= AI_LIMIT) continue;
      at.set(id, at.size);
    }
    const text = zipText(lines.join('\n'));
    const row = [id, aiSummary(lines)];
    for (let i = 0; i < text.length; i += AI_CHUNK) row.push(text.slice(i, i + AI_CHUNK));
    rows.push([at.get(id), row]);
    saved.push(lines);
  }
  if (!rows.length) return saved;
  // 예전 줄이 더 길었으면 남는 칸을 비웁니다.
  const width = Math.max(sheet.getLastColumn(), ...rows.map(([, row]) => row.length));
  if (width > sheet.getMaxColumns()) sheet.insertColumnsAfter(sheet.getMaxColumns(), width - sheet.getMaxColumns());
  putRows(sheet, 1, 1, rows.map(([i, row]) => [i, [...row, ...Array(width - row.length).fill('')]]), true);
  return saved;
}

/** 백업에 있는 판들을 나눠 읽어 하나씩 넘깁니다. limit이 있으면 최근 그만큼만 */
function eachAiRun(name, limit, use) {
  const sheet = aiBackupTab(name);
  const last = sheet ? sheet.getLastRow() : 0;
  for (let row = Math.max(1, limit ? last - limit + 1 : 1); row <= last; row += 100) {
    const values = sheet.getRange(row, 3, Math.min(100, last - row + 1), Math.max(sheet.getLastColumn() - 2, 1)).getValues();
    for (const cells of values) if (cells[0] !== '') use(unzipText(cells.join('')).split('\n'));
  }
}

/** 함께 쓰던 예전 백업을 캐릭터별로 나눕니다. 도중에 멈추면 다음에 처음부터 다시 하고, 끝나야 이름을 바꿉니다. */
function splitOldBackup() {
  const old = SpreadsheetApp.getActive().getSheetByName(AI_OLD_BACKUP);
  if (!old) return;
  const last = old.getLastRow();
  for (let row = 1; row <= last; row += 50) {
    const values = old.getRange(row, 1, Math.min(50, last - row + 1), old.getLastColumn()).getValues();
    const runs = values.filter(cells => cells[0] !== '').map(cells => cells.slice(1).join('').split('\n'));
    for (const [name, group] of groupAiRuns(runs)) {
      if (backupAiRuns(name, group).length < group.length) throw new Error('예전 AI 기록을 다 옮기지 못했습니다.');
    }
  }
  old.setName(AI_OLD_DONE);
}

/* ───────────── 표 ───────────── */

/** 한 판의 판 정보와, 챕터와 위치까지 채운 줄들 */
function readAiRun(lines) {
  const names = lines[1].split('\t');
  const items = lines.slice(2).map(line => Object.fromEntries(line.split('\t').map((value, i) => [names[i], value])));
  markChapters(items);
  return { run: JSON.parse(lines[0]), items };
}

/** 어느 PC에서 온 판인지. '기록 이름 바꾸기'로 정한 이름이 있으면 그 이름입니다. */
const AI_SENDERS = new Map();
function aiSender(pc) {
  if (!AI_SENDERS.has(pc)) AI_SENDERS.set(pc, shownName(pc)); // 판마다 다시 찾으면 느립니다.
  return AI_SENDERS.get(pc);
}

/** A1 메모로 탭을 찾습니다. 탭 이름을 바꿔도 찾습니다. */
function findNoted(title, note) {
  const book = SpreadsheetApp.getActive();
  const isMine = sheet => sheet && sheet.getRange(1, 1).getNote() === note;
  const sheet = book.getSheetByName(title);
  return isMine(sheet) ? sheet : book.getSheets().find(isMine) || null;
}

// 캐릭터마다 AI 탭을 놓는 순서. 탭 이름 뒤에 붙는 말입니다.
const AI_ORDER = ['통계', '', '전투'];

/** 보이는 AI 탭들을 놓을 순서대로 돌려줍니다. */
function aiTabsInOrder(book) {
  const tabs = new Map(book.getSheets().filter(sheet => !sheet.isSheetHidden()).map(sheet => [sheet.getName(), sheet]));
  return aiNames().flatMap(name => AI_ORDER.map(end => tabs.get(name + end))).filter(Boolean);
}

/** AI 탭들을 캐릭터끼리 모아 맨 앞에 둡니다. 이미 순서가 맞으면 아무것도 하지 않습니다. */
function orderAiTabs() {
  const book = SpreadsheetApp.getActive();
  const tabs = aiTabsInOrder(book);
  if (tabs.every((tab, i) => tab.getIndex() === i + 1)) return;
  SpreadsheetApp.flush();
  const open = book.getActiveSheet();
  tabs.forEach((tab, i) => {
    if (tab.getIndex() === i + 1) return;
    book.setActiveSheet(tab);
    book.moveActiveSheet(i + 1);
  });
  book.setActiveSheet(open);
  SpreadsheetApp.flush();
}

/** 비어 있는 탭을 만들거나 찾습니다. 같은 이름으로 직접 만든 탭에 내용이 있으면 건드리지 않습니다. */
function emptyTab(name, place) {
  const book = SpreadsheetApp.getActive();
  let title = name;
  let sheet = book.getSheetByName(title);
  for (let n = 2; sheet && sheet.getLastRow() > 0; n++) {
    title = `${name} (${n})`;
    sheet = book.getSheetByName(title);
  }
  if (sheet) return sheet;
  return addTab(title, place);
}

/** 새 탭을 만듭니다. 밀린 작업이 있을 때 탭을 만들거나, 만들자마자 한꺼번에 꾸미면 구글이 1분 넘게 멈추므로 앞뒤로 먼저 저장합니다. */
function addTab(title, place) {
  SpreadsheetApp.flush();
  const sheet = SpreadsheetApp.getActive().insertSheet(title, place);
  SpreadsheetApp.flush();
  return sheet;
}

/** 표의 모양과 제목 줄. 제목은 firstRow 바로 윗줄입니다. 빈 칸도 시트의 칸 수 한도에 들어가므로 남는 열을 없앱니다. */
function drawTable(sheet, firstRow, columns, format, widths) {
  const width = columns.length;
  const extra = sheet.getMaxColumns() - width;
  if (extra < 0) sheet.insertColumnsAfter(sheet.getMaxColumns(), -extra);
  if (extra > 0) sheet.deleteColumns(width + 1, extra);
  sheet.getRange(1, 1, sheet.getMaxRows(), width).setHorizontalAlignment('center').setVerticalAlignment('middle').setWrapStrategy(SpreadsheetApp.WrapStrategy.CLIP);
  sheet.getRange(1, 1, firstRow - 1, width).setFontWeight('bold');
  sheet.getRange(1, 1).setHorizontalAlignment('left').setWrapStrategy(SpreadsheetApp.WrapStrategy.OVERFLOW);
  sheet.getRange(firstRow - 1, 1, 1, width).setValues([columns]).setBackground('#eeeeee');
  columns.forEach((column, i) => {
    sheet.getRange(firstRow, i + 1, sheet.getMaxRows() - firstRow + 1, 1).setNumberFormat(format(column));
    sheet.setColumnWidth(i + 1, widths[i]);
  });
  sheet.setFrozenRows(firstRow - 1);
  SpreadsheetApp.flush();
}

/** [몇 번째 줄, 값들]을 적습니다. 이어진 줄은 한 번에 적습니다. */
function putRows(sheet, firstRow, column, rows, asText) {
  const sorted = [...new Map(rows)].sort((a, b) => a[0] - b[0]);
  if (!sorted.length) return;
  const missing = firstRow + sorted[sorted.length - 1][0] - sheet.getMaxRows();
  if (missing > 0) sheet.insertRowsAfter(sheet.getMaxRows(), missing + 500);
  for (let i = 0; i < sorted.length;) {
    let end = i + 1;
    while (end < sorted.length && end - i < 3000 && sorted[end][0] === sorted[end - 1][0] + 1) end++;
    const range = sheet.getRange(firstRow + sorted[i][0], column, end - i, sorted[i][1].length);
    if (asText) range.setNumberFormat('@');
    range.setValues(sorted.slice(i, end).map(row => row[1]));
    i = end;
  }
}

/** 판 번호가 마지막 열인 표에서 온 판의 줄만 바꾸고, 늘어난 줄은 맨 아래에 붙입니다. 표에 있는 판 번호를 모두 돌려줍니다. */
function updateRuns(sheet, firstRow, column, width, runs) {
  const count = Math.max(sheet.getLastRow() - firstRow + 1, 0);
  const ids = count ? sheet.getRange(firstRow, column + width - 1, count, 1).getValues().map(row => row[0]) : [];
  while (ids.length && ids[ids.length - 1] === '') ids.pop();
  const places = new Map([...runs.keys()].map(id => [id, []]));
  ids.forEach((id, i) => { if (places.has(id)) places.get(id).push(i); });
  let end = ids.length;
  const changed = [];
  for (const [id, rows] of runs) {
    const at = places.get(id);
    rows.forEach((row, i) => changed.push([i < at.length ? at[i] : end++, row]));
    at.slice(rows.length).forEach(i => changed.push([i, Array(width).fill('')]));
  }
  putRows(sheet, firstRow, column, changed);
  return new Set([...ids, ...[...runs].filter(([, rows]) => rows.length).map(([id]) => id)].filter(id => id !== ''));
}
