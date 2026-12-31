/**
 * AI가 플레이한 선택을 'ai사일런트'처럼 캐릭터마다 탭 하나에 계속 쌓습니다.
 * 직접 누른 기록(판마다 탭 하나)과는 따로이고, 서로 섞이지 않습니다.
 * 6행부터가 데이터이고 위쪽은 통계입니다. 같은 판이 다시 오면 그 판의 줄만 바꾸고, 새 줄은 맨 아래에 덧붙입니다.
 * 탭에는 최근 판만 보여주고, 모든 판은 캐릭터마다 하나씩 있는 숨긴 백업 탭에 압축해 둡니다. 통계는 백업의 모든 판으로 냅니다.
 */
const AI_TAB = 'ai{캐릭터}';
// 탭 이름에 쓸 짧은 이름
const AI_NAMES = { '네크로바인더': '네크', '아이언클래드': '아이언' };
// 숨긴 백업 탭. AI 탭을 지워도 시트를 다시 열거나 새 기록이 오면 여기서 되살립니다.
// 한 판이 한 줄입니다. 1열 판 번호, 2열 통계에 쓸 요약, 3열부터 압축한 기록
const AI_BACKUP = '_AI기록 {탭}';
// 0.4.10까지 모든 캐릭터가 함께 쓰던 백업 탭. 처음 한 번 캐릭터별로 나누고 이름만 바꿔 남겨 둡니다.
const AI_OLD_BACKUP = '_AI기록 원본';
const AI_OLD_DONE = '_AI기록 원본 (나누기 전)';
const AI_CHUNK = 40000;
const AI_ZIPPED = 'gz:';
const AI_BLOCKS = ['지도 선택', '미지 선택', '카드 선택', '상인 선택', '그 외 (휴식·보물·보상)'];
const AI_COLUMNS = ['판', '결과', '위치', '종류', '고른 것', '최선', '최선과 차이', '승률변화', '현재 승률', 'AI가 고를 비율', '선택지', '가진 카드', '유물', '포션', 'PC', '판 번호'];
// 가진 것은 카드 선택과 상인 선택에만 보여줍니다.
const AI_HELD = ['가진 카드', '유물', '포션'];
// 열 구성을 바꾸면 이 값도 바꿉니다. 예전 구성으로 만든 탭은 다음 기록이 올 때 백업으로 새로 그립니다.
const AI_LAYOUT = 'AI 구성 2';
const AI_WIDTHS = { '판': 120, '결과': 50, '위치': 110, '종류': 80, '고른 것': 150, '최선': 150, '최선과 차이': 95, '승률변화': 95, '현재 승률': 95, 'AI가 고를 비율': 95, '선택지': 260, '가진 카드': 360, '유물': 200, '포션': 150, 'PC': 100, '판 번호': 60 };
const AI_NUMBERS = ['최선과 차이', '승률변화', '현재 승률', 'AI가 고를 비율'];
const AI_FIRST_ROW = 6;
// 캐릭터마다 보관할 판의 최대 개수
const AI_LIMIT = 1000;
// 캐릭터 탭에 보여줄 최근 판의 개수. 구글 시트는 파일 하나에 1,000만 칸까지라, 전부 보여주면 넘칠 수 있습니다.
const AI_SHOWN = 200;
// 이만큼 넘치면 오래된 판의 줄을 탭에서 뺍니다. (백업에는 남습니다)
const AI_SPARE = 30;
// 모드가 여러 판을 한 번에 보낼 때 판 사이에 넣는 줄
const RUN_BREAK = '-----';

/** 모드가 보낸 판들을 나눠서 AI 기록은 AI 탭에, 나머지는 원래 자리에 저장합니다. */
function saveRuns(lines, shared) {
  const runs = [[]];
  for (const line of lines) {
    if (line === RUN_BREAK) runs.push([]);
    else runs[runs.length - 1].push(line);
  }
  const ai = [];
  let count = 0;
  let problem = null;
  for (const run of runs) {
    try {
      const ready = shared ? checkShared(run) : run;
      if (ready.length < 3) throw new Error('받은 선택 기록이 없습니다.');
      if (JSON.parse(ready[0]).ai === true) ai.push(ready);
      else count += saveLog(ready);
    } catch (error) {
      // 한 판이 잘못돼도 같이 온 다른 판은 저장합니다.
      problem = error;
      console.warn('저장하지 못한 판: ' + error);
    }
  }
  if (ai.length) count += saveAiRuns(ai);
  if (problem && !count) throw problem;
  return count;
}

function saveAiRuns(runs) {
  splitOldBackup();
  let count = 0;
  let full = '';
  for (const [name, group] of groupAiRuns(runs)) {
    const saved = backupAiRuns(name, group);
    if (saved.length < group.length) full = `${name} 기록이 가득 찼습니다. (${AI_LIMIT}판)`;
    if (!saved.length) continue;
    writeAiTabs(name, saved);
    count += saved.reduce((sum, lines) => sum + lines.length - 2, 0);
  }
  if (full) console.warn(full);
  // 다른 캐릭터의 판은 저장됐으므로, 저장한 것이 하나도 없을 때만 오류로 답합니다.
  if (full && !count) throw new Error(full);
  return count;
}

/** 저장한 판들을 AI 탭, 전투 탭, 통계에 적습니다. */
function writeAiTabs(name, runs) {
  if (isAiTabReady(name)) writeAiTab(name, runs);
  else rebuildAiTab(name);
  try {
    saveAiFights(name, runs);
  } catch (error) {
    console.warn('전투 탭을 적지 못했습니다: ' + error); // 백업에는 이미 저장됐습니다.
  }
  try {
    // 모든 판을 다시 세는 일이라 느립니다. 끝난 판이 왔거나 마지막으로 센 지 오래됐을 때만 합니다.
    if (runs.some(lines => JSON.parse(lines[0]).result) || areAiStatsOld(name)) refreshAiStats(name);
  } catch (error) {
    console.warn('통계를 만들지 못했습니다: ' + error);
  }
}

function groupAiRuns(runs) {
  const tabs = new Map();
  for (const lines of runs) {
    const character = JSON.parse(lines[0]).character;
    const name = AI_TAB.replace('{캐릭터}', AI_NAMES[character] || character).replace(/[\[\]*?:\/\\]/g, ' ');
    if (!tabs.has(name)) tabs.set(name, []);
    tabs.get(name).push(lines);
  }
  return tabs;
}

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
    sheet = book.insertSheet(AI_BACKUP.replace('{탭}', name), book.getNumSheets());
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

/** 시트를 열 때 지워진 AI 탭을 백업에서 되살립니다. */
function restoreAiTabs() {
  for (const name of aiNames()) {
    if (!findAiTab(name)) rebuildAiTab(name);
    if (!findFightTab(name)) rebuildAiFights(name);
  }
}

/** AI 탭은 A1 메모로 알아봅니다. 탭 이름을 바꿔도 찾습니다. */
function findAiTab(name) {
  const book = SpreadsheetApp.getActive();
  const isMine = sheet => sheet && sheet.getRange(1, 1).getNote() === 'AI 기록 ' + name;
  const sheet = book.getSheetByName(name);
  return isMine(sheet) ? sheet : book.getSheets().find(isMine) || null;
}

function isAiTabReady(name) {
  const sheet = findAiTab(name);
  return sheet !== null && sheet.getRange(2, 1).getNote() === AI_LAYOUT;
}

/** 열 구성이 예전 것인 AI 탭을 백업으로 새로 그리고, 통계를 다시 셉니다. */
function updateAiTabs() {
  const lock = LockService.getScriptLock();
  lock.waitLock(20000);
  try {
    splitOldBackup();
    for (const name of aiNames()) {
      if (!isAiTabReady(name)) rebuildAiTab(name);
      if (!findFightTab(name)) rebuildAiFights(name);
      refreshAiStats(name);
    }
  } finally {
    lock.releaseLock();
  }
}

/** 묶음마다 보일 열과 시작 열 */
function aiLayout() {
  let start = 1;
  return AI_BLOCKS.map((title, i) => {
    const columns = AI_COLUMNS.filter(name => (name !== '종류' || i === 2 || i === 4) && (!AI_HELD.includes(name) || i === 2 || i === 3));
    const block = { title, columns, start };
    start += columns.length + 1;
    return block;
  });
}

function aiTab(name, layout) {
  const found = findAiTab(name);
  if (found && isAiTabReady(name)) return found;
  const book = SpreadsheetApp.getActive();
  if (found) {
    found.clear();
    found.getRange(1, 1).setNote('AI 기록 ' + name); // 도중에 멈춰도 다음에 이 탭을 다시 찾습니다.
  }
  let title = name;
  let sheet = found || book.getSheetByName(title);
  // 같은 이름으로 직접 만든 탭에 내용이 있으면 건드리지 않습니다.
  for (let n = 2; sheet && !found && sheet.getLastRow() > 0; n++) {
    title = `${name} (${n})`;
    sheet = book.getSheetByName(title);
  }
  if (!sheet) sheet = book.insertSheet(title, 0);

  const end = layout[layout.length - 1];
  const width = end.start + end.columns.length - 1;
  if (width > sheet.getMaxColumns()) sheet.insertColumnsAfter(sheet.getMaxColumns(), width - sheet.getMaxColumns());
  sheet.getRange(1, 1, sheet.getMaxRows(), width).setHorizontalAlignment('center').setVerticalAlignment('middle').setWrapStrategy(SpreadsheetApp.WrapStrategy.CLIP);
  sheet.getRange(1, 1, AI_FIRST_ROW - 1, width).setFontWeight('bold');
  sheet.getRange(1, 1).setHorizontalAlignment('left').setWrapStrategy(SpreadsheetApp.WrapStrategy.OVERFLOW);
  for (const block of layout) {
    const letter = title => {
      let n = block.start + block.columns.indexOf(title);
      let text = '';
      for (; n > 0; n = Math.floor((n - 1) / 26)) text = String.fromCharCode(65 + (n - 1) % 26) + text;
      return `${text}${AI_FIRST_ROW}:${text}`;
    };
    const diff = letter('최선과 차이');
    sheet.getRange(2, block.start).setValue(block.title).setBackground('#d9ead3');
    sheet.getRange(3, block.start, 1, 4).setValues([['선택 횟수', '최선 비율', '최선과 차이 평균', '승률변화 평균']]).setWrapStrategy(SpreadsheetApp.WrapStrategy.WRAP);
    sheet.getRange(4, block.start, 1, 4).setNumberFormats([['0', '0.0%', '0.00%', '0.00%']])
      .setFormulas([[`=COUNTA(${letter('판')})`, `=IFERROR(COUNTIF(${diff},0)/COUNT(${diff}),"")`, `=IFERROR(AVERAGE(${diff}),"")`, `=IFERROR(AVERAGE(${letter('승률변화')}),"")`]]);
    sheet.getRange(5, block.start, 1, block.columns.length).setValues([block.columns]).setBackground('#eeeeee');
    block.columns.forEach((title, i) => {
      sheet.getRange(AI_FIRST_ROW, block.start + i, sheet.getMaxRows() - AI_FIRST_ROW + 1, 1).setNumberFormat(AI_NUMBERS.includes(title) ? '0.00%' : '@');
      sheet.setColumnWidth(block.start + i, AI_WIDTHS[title]);
    });
    if (block !== end) sheet.setColumnWidth(block.start + block.columns.length, 30);
  }
  sheet.setFrozenRows(AI_FIRST_ROW - 1);
  sheet.getRange(1, 1).setNote('AI 기록 ' + name);
  return sheet;
}

/** 백업에 있는 최근 판들로 AI 탭을 새로 만듭니다. */
function rebuildAiTab(name) {
  const runs = [];
  eachAiRun(name, AI_SHOWN, lines => runs.push(lines));
  if (runs.length) writeAiTab(name, runs);
}

function writeAiTab(name, runs) {
  const layout = aiLayout();
  const sheet = aiTab(name, layout);
  const added = layout.map(() => new Map(runs.map(lines => [JSON.parse(lines[0]).id, []])));
  for (const lines of runs) for (const choice of aiChoices(lines)) added[choice.block].get(choice.cells['판 번호']).push(layout[choice.block].columns.map(title => choice.cells[title]));
  const shown = new Set();
  layout.forEach((block, b) => updateRuns(sheet, AI_FIRST_ROW, block.start, block.columns.length, added[b]).forEach(id => shown.add(id)));
  if (shown.size > AI_SHOWN + AI_SPARE) trimAiTab(name, sheet, layout);
  sheet.getRange(2, 1).setNote(AI_LAYOUT); // 다 적은 다음에 표시해야, 도중에 멈춘 탭을 다시 그립니다.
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

/** 최근 판만 남기고 오래된 판의 줄을 탭에서 뺍니다. 백업은 그대로입니다. */
function trimAiTab(name, sheet, layout) {
  const backup = aiBackupTab(name);
  const last = backup.getLastRow();
  const from = Math.max(1, last - AI_SHOWN + 1);
  const keep = new Set(backup.getRange(from, 1, last - from + 1, 1).getValues().map(row => row[0]));
  const count = sheet.getLastRow() - AI_FIRST_ROW + 1;
  let longest = 0;
  for (const block of layout) {
    const size = block.columns.length;
    const rows = sheet.getRange(AI_FIRST_ROW, block.start, count, size).getValues().filter(row => keep.has(row[size - 1]));
    longest = Math.max(longest, rows.length);
    putRows(sheet, AI_FIRST_ROW, block.start, Array.from({ length: count }, (_, i) => [i, rows[i] || Array(size).fill('')]));
  }
  const spare = sheet.getMaxRows() - (AI_FIRST_ROW - 1 + longest) - 500;
  if (spare > 0) sheet.deleteRows(sheet.getMaxRows() - spare + 1, spare);
}

/** 어느 PC에서 온 판인지. '기록 이름 바꾸기'로 정한 이름이 있으면 그 이름입니다. */
const AI_SENDERS = new Map();
function aiSender(pc) {
  if (!AI_SENDERS.has(pc)) AI_SENDERS.set(pc, shownName(pc)); // 판마다 다시 찾으면 느립니다.
  return AI_SENDERS.get(pc);
}

/** 한 판의 기록을 선택 하나당 한 줄로 줄입니다. */
function aiChoices(lines) {
  const run = JSON.parse(lines[0]);
  const names = lines[1].split('\t');
  const items = lines.slice(2).map(line => Object.fromEntries(line.split('\t').map((value, i) => [names[i], value])));
  markChapters(items);
  fillHeld(items);
  const choices = new Map();
  for (const item of items) {
    if (item.kind === FIGHT_KIND) continue; // 전투는 전투 탭에 따로 적습니다. (AiFights)
    if (!choices.has(item.no)) choices.set(item.no, []);
    choices.get(item.no).push(item);
  }
  const usual = { '지도': 0, '이벤트': 1, '상점': 3, '휴식': 4, '유물 상자': 4, '보상': 4, '수정구': 4, '기타': 4 };
  const percent = value => (value * 100).toFixed(1) + '%';
  return [...choices.values()].map(options => {
    const first = options[0];
    const mine = options.filter(item => item.picked === '1');
    const scored = options.filter(item => item.win !== '');
    const best = scored.length ? scored.reduce((a, b) => Number(b.win) > Number(a.win) ? b : a) : null;
    const win = mine.length === 1 && mine[0].win !== '' ? Number(mine[0].win) : '';
    return {
      block: first.kind in usual ? usual[first.kind] : 2,
      cells: {
        '판': run.time,
        '결과': run.result || '진행 중',
        '위치': `${first.chapter}-${first.room} ${first.place}`.trim(),
        '종류': first.kind,
        '고른 것': mine.map(item => item.option).join(', '),
        '최선': !best ? '' : win === Number(best.win) ? mine[0].option : best.option,
        '최선과 차이': win === '' ? '' : win - best.win,
        '승률변화': win === '' ? '' : win - first.base,
        '현재 승률': first.base === '' ? '' : Number(first.base),
        'AI가 고를 비율': mine.length === 1 && mine[0].share !== '' ? Number(mine[0].share) : '',
        '가진 카드': first.deckCards,
        '유물': first.relicNames,
        '포션': first.potionNames,
        '선택지': options.map(item => item.win === '' ? item.option : `${item.option} ${percent(item.win)}`).join(' / '),
        'PC': aiSender(run.pc),
        '판 번호': run.id,
      },
    };
  });
}
