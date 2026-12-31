/**
 * AI가 플레이한 선택을 'ai사일런트'처럼 캐릭터마다 탭 하나에 계속 쌓습니다.
 * 직접 누른 기록(판마다 탭 하나)과는 따로이고, 서로 섞이지 않습니다.
 * 6행부터가 데이터이고 위쪽은 통계입니다. 같은 판이 다시 오면 그 판의 줄만 바꿉니다.
 */
const AI_TAB = 'ai{캐릭터}';
// 탭 이름에 쓸 짧은 이름
const AI_NAMES = { '네크로바인더': '네크', '아이언클래드': '아이언' };
// 숨긴 백업 탭. AI 탭을 지워도 시트를 다시 열거나 새 기록이 오면 여기서 되살립니다. 한 판이 한 줄입니다.
const AI_BACKUP = '_AI기록 원본';
const AI_CHUNK = 40000;
const AI_BLOCKS = ['지도 선택', '미지 선택', '카드 선택', '상인 선택', '그 외 (휴식·보물·보상)'];
const AI_COLUMNS = ['판', '결과', '위치', '종류', '고른 것', '최선', '최선과 차이', '승률변화', '현재 승률', 'AI가 고를 비율', '선택지', '가진 카드', '유물', '포션', 'PC', '판 번호'];
// 가진 것은 카드 선택과 상인 선택에만 보여줍니다.
const AI_HELD = ['가진 카드', '유물', '포션'];
// 열 구성을 바꾸면 이 값도 바꿉니다. 예전 구성으로 만든 탭은 다음 기록이 올 때 백업으로 새로 그립니다.
const AI_LAYOUT = 'AI 구성 2';
const AI_WIDTHS = { '판': 120, '결과': 50, '위치': 110, '종류': 80, '고른 것': 150, '최선': 150, '최선과 차이': 95, '승률변화': 95, '현재 승률': 95, 'AI가 고를 비율': 95, '선택지': 260, '가진 카드': 360, '유물': 200, '포션': 150, 'PC': 100, '판 번호': 60 };
const AI_NUMBERS = ['최선과 차이', '승률변화', '현재 승률', 'AI가 고를 비율'];
const AI_FIRST_ROW = 6;
// 탭 하나에 쌓을 판의 최대 개수
const AI_LIMIT = 1000;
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
  backupAiRuns(runs);
  let all = null;
  for (const [name, group] of groupAiRuns(runs)) {
    // 탭이 지워졌거나 열 구성이 예전 것이면 백업에 있는 판까지 모두 다시 적습니다.
    const ready = isAiTabReady(name);
    if (!ready) all = all || groupAiRuns(readAiBackup());
    writeAiTab(name, ready ? group : all.get(name));
    try {
      saveAiFights(name, group);
    } catch (error) {
      console.warn('전투 탭을 적지 못했습니다: ' + error); // 백업에는 이미 저장됐습니다.
    }
  }
  return runs.reduce((sum, lines) => sum + lines.length - 2, 0);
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

function backupAiRuns(runs) {
  const book = SpreadsheetApp.getActive();
  let sheet = book.getSheetByName(AI_BACKUP);
  if (!sheet) {
    sheet = book.insertSheet(AI_BACKUP, book.getNumSheets());
    sheet.hideSheet();
  }
  const last = sheet.getLastRow();
  const ids = last ? sheet.getRange(1, 1, last, 1).getValues().map(row => row[0]) : [];
  for (const lines of runs) {
    const id = JSON.parse(lines[0]).id;
    const text = lines.join('\n');
    const row = [id];
    for (let i = 0; i < text.length; i += AI_CHUNK) row.push(text.slice(i, i + AI_CHUNK));
    let at = ids.indexOf(id);
    if (at < 0) {
      if (ids.length >= AI_LIMIT) throw new Error(`AI 기록이 가득 찼습니다. (${AI_LIMIT}판)`);
      at = ids.push(id) - 1;
    }
    if (at + 1 > sheet.getMaxRows()) sheet.insertRowsAfter(sheet.getMaxRows(), 500);
    sheet.getRange(at + 1, 1, 1, row.length).setNumberFormat('@').setValues([row]);
  }
}

function readAiBackup() {
  const sheet = SpreadsheetApp.getActive().getSheetByName(AI_BACKUP);
  if (!sheet || !sheet.getLastRow()) return [];
  return sheet.getRange(1, 1, sheet.getLastRow(), sheet.getLastColumn()).getValues().filter(row => row[0] !== '').map(row => row.slice(1).join('').split('\n'));
}

/** 시트를 열 때 지워진 AI 탭을 백업에서 되살립니다. */
function restoreAiTabs() {
  for (const [name, runs] of groupAiRuns(readAiBackup())) {
    if (!findAiTab(name)) writeAiTab(name, runs);
    if (!findFightTab(name)) writeAiFights(name, runs);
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

/** 열 구성이 예전 것인 AI 탭을 백업으로 새로 그립니다. */
function updateAiTabs() {
  const lock = LockService.getScriptLock();
  lock.waitLock(20000);
  try {
    for (const [name, runs] of groupAiRuns(readAiBackup())) if (!isAiTabReady(name)) writeAiTab(name, runs);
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

function writeAiTab(name, runs) {
  const layout = aiLayout();
  const sheet = aiTab(name, layout);
  const end = layout[layout.length - 1];
  const width = end.start + end.columns.length - 1;
  const old = Math.max(sheet.getLastRow() - AI_FIRST_ROW + 1, 0);
  const values = old ? sheet.getRange(AI_FIRST_ROW, 1, old, width).getValues() : [];
  const incoming = new Set(runs.map(lines => JSON.parse(lines[0]).id));

  const added = layout.map(() => []);
  for (const lines of runs) for (const choice of aiChoices(lines)) added[choice.block].push(choice.cells);
  const results = new Map();
  const blocks = layout.map((block, b) => {
    const size = block.columns.length;
    const kept = values.map(row => row.slice(block.start - 1, block.start - 1 + size)).filter(row => row[size - 1] !== '' && !incoming.has(row[size - 1]));
    const rows = [...kept, ...added[b].map(cells => block.columns.map(title => cells[title]))];
    for (const row of rows) results.set(row[size - 1], row[1]);
    return rows;
  });

  const height = Math.max(old, ...blocks.map(rows => rows.length));
  const missing = AI_FIRST_ROW + height - 1 - sheet.getMaxRows();
  if (missing > 0) sheet.insertRowsAfter(sheet.getMaxRows(), missing + 500);
  const grid = Array.from({ length: height }, () => Array(width).fill(''));
  blocks.forEach((rows, b) => rows.forEach((row, r) => row.forEach((value, c) => { grid[r][layout[b].start - 1 + c] = value; })));
  if (height) sheet.getRange(AI_FIRST_ROW, 1, height, width).setValues(grid);
  sheet.getRange(2, 1).setNote(AI_LAYOUT); // 다 적은 다음에 표시해야, 도중에 멈춘 탭을 다시 그립니다.

  const tally = result => [...results.values()].filter(value => value === result).length;
  const won = tally('승리');
  const over = won + tally('패배');
  sheet.getRange(1, 1).setValue(`${results.size}판 · 승리 ${won} · 패배 ${over - won} · 중단 ${tally('중단')} · 진행 중 ${results.size - over - tally('중단')}${over ? ` · 승률 ${(won / over * 100).toFixed(1)}%` : ''}`);
  try {
    refreshAiStats(name);
  } catch (error) {
    console.warn('통계를 만들지 못했습니다: ' + error); // 데이터는 이미 저장됐습니다.
  }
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
