'use strict';

const headless = process.argv[3] === 'headless';
const port = headless ? 39224 : 39223;
const endpoint = 'http://127.0.0.1:' + port;
const startedMessage = headless
    ? '헤드리스 Chrome을 시작했습니다.'
    : '위하고 결과 창을 열었습니다. 이 화면에서 계속 조작하세요.';
const wehago = 'https://www.wehago.com';
const deadline = setTimeout(() => {
    console.error('Chrome 조회 시간이 초과됐습니다.');
    process.exit(1);
}, 6500);
let socket;

async function getWorkTabs() {
    const response = await fetch(endpoint + '/json/list');
    if (!response.ok) throw Error('실행용 Chrome에 연결할 수 없습니다.');
    return (await response.json()).filter((tab) => {
        if (tab.type !== 'page' || !tab.webSocketDebuggerUrl) return false;
        const url = new URL(tab.url);
        return url.origin === 'http://localhost'
            && ['/rhymix/', '/rhymix/index.php'].includes(url.pathname)
            && url.searchParams.get('module') === 'moonster_wehago'
            && url.searchParams.get('act') === 'dispMoonster_wehagoContent';
    });
}

async function placeChromeBehind() {
    const {execFile} = require('node:child_process');
    const {promisify} = require('node:util');
    try {
        await promisify(execFile)(
            'C:/Windows/System32/WindowsPowerShell/v1.0/powershell.exe',
            ['-NoProfile', '-NonInteractive', '-Command', "$ErrorActionPreference='Stop'\nAdd-Type @\"\nusing System;\nusing System.Runtime.InteropServices;\npublic static class WorkWindow {\n    [DllImport(\"user32.dll\")] public static extern bool ShowWindow(IntPtr hwnd, int command);\n    [DllImport(\"user32.dll\")] public static extern bool SetWindowPos(IntPtr hwnd, IntPtr after, int x, int y, int width, int height, uint flags);\n}\n\"@\n$matches=Get-CimInstance Win32_Process -Filter \"Name='chrome.exe'\" | Where-Object {\n    $_.CommandLine -match '(?:^|\\s)--remote-debugging-port=39223(?:\\s|$)' -and $_.CommandLine -match 'MoonsterWehagoChrome(?:\"|\\s|$)'\n}\nforeach($proc in $matches) {\n    $hwnd=(Get-Process -Id $proc.ProcessId -ErrorAction SilentlyContinue).MainWindowHandle\n    if(!$hwnd){continue}\n    [void][WorkWindow]::ShowWindow($hwnd,4)\n    if([WorkWindow]::SetWindowPos($hwnd,[IntPtr]1,0,0,860,620,0x0052)){return}\n}\nthrow 'Work window placement failed'"],
            {windowsHide: true, timeout: 3500}
        );
        return startedMessage;
    } catch {
        return startedMessage + ' 창 크기나 배치를 자동으로 조정하지 못했습니다.';
    }
}

async function openChrome() {
    let tabs;
    try {
        tabs = await getWorkTabs();
    } catch (error) {
        if (error.cause?.code !== 'ECONNREFUSED') throw error;
        tabs = [];
    }
    if (tabs.length) {
        if (headless) return startedMessage;
        const tab = tabs[0];
        const send = await connect(tab);
        const nextUrl = new URL(tab.url);
        nextUrl.hash = 'result';
        const {result} = await send('Runtime.evaluate', {
            expression: 'Boolean(document.getElementById("moon-wehago-workspace"))',
            returnByValue: true,
        });
        if (tab.url !== nextUrl.href) {
            await send('Page.navigate', {url: nextUrl.href});
        }
        if (!result.value) {
            await send('Page.reload');
        }
        return placeChromeBehind();
    }

    const chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
    const {existsSync} = require('node:fs');
    const {join} = require('node:path');
    const {spawn} = require('node:child_process');
    if (!existsSync(chrome) || !process.env.LOCALAPPDATA) {
        throw Error('이 Windows 계정에서 Chrome 실행 경로를 찾을 수 없습니다.');
    }
    const profile = join(process.env.LOCALAPPDATA, headless ? 'MoonsterWehagoHeadless' : 'MoonsterWehagoChrome');
    const url = 'http://localhost/rhymix/?module=moonster_wehago&act=dispMoonster_wehagoContent#result';
    const child = spawn(chrome, [
        '--remote-debugging-address=127.0.0.1',
        '--remote-debugging-port=' + port,
        ...(headless ? ['--headless', '--window-size=1440,1000'] : ['--window-size=860,620', '--start-minimized']),
        '--user-data-dir=' + profile,
        '--no-first-run',
        url,
    ], {detached: true, stdio: 'ignore'});
    await new Promise((resolve, reject) => {
        child.once('spawn', resolve);
        child.once('error', reject);
    });
    child.unref();
    for (let attempt = 0; attempt < 16; attempt++) {
        await new Promise((resolve) => setTimeout(resolve, 250));
        const readyTabs = await getWorkTabs().catch(() => []);
        if (readyTabs.length) return headless ? startedMessage : placeChromeBehind();
    }
    throw Error('Chrome을 시작했지만 위하고 탭 연결을 확인하지 못했습니다.');
}

async function stopChrome() {
    const closedMessage = headless ? '헤드리스 Chrome을 종료했습니다.' : '실행용 Chrome을 종료했습니다.';
    let version;
    try {
        const response = await fetch(endpoint + '/json/version');
        if (!response.ok) throw Error('작업용 Chrome 상태를 확인할 수 없습니다.');
        version = await response.json();
    } catch (error) {
        if (error.cause?.code === 'ECONNREFUSED') return '작업용 Chrome이 이미 종료되어 있습니다.';
        throw error;
    }

    const browserUrl = new URL(version.webSocketDebuggerUrl);
    if (browserUrl.origin !== 'ws://127.0.0.1:' + port || !browserUrl.pathname.startsWith('/devtools/browser/')) {
        throw Error('작업용 Chrome 연결을 확인할 수 없습니다.');
    }
    const send = await connect(version);
    await Promise.race([
        send('Browser.close').catch(() => {}),
        new Promise((resolve) => socket.addEventListener('close', resolve, {once: true})),
    ]);
    for (let attempt = 0; attempt < 16; attempt++) {
        try {
            await fetch(endpoint + '/json/version', {signal: AbortSignal.timeout(300)});
        } catch (error) {
            if (error.cause?.code === 'ECONNREFUSED') return closedMessage;
        }
        await new Promise((resolve) => setTimeout(resolve, 150));
    }
    throw Error('작업용 Chrome의 종료를 확인하지 못했습니다.');
}

async function connect(tab) {
    socket = new WebSocket(tab.webSocketDebuggerUrl);
    const pending = new Map();
    let id = 0;
    socket.addEventListener('message', ({data}) => {
        const message = JSON.parse(data);
        const waiter = pending.get(message.id);
        if (!waiter) return;
        pending.delete(message.id);
        if (message.error) waiter.reject(Error(message.error.message));
        else waiter.resolve(message.result);
    });
    await new Promise((resolve, reject) => {
        socket.addEventListener('open', resolve, {once: true});
        socket.addEventListener('error', () => reject(Error('Chrome 디버깅 연결에 실패했습니다.')), {once: true});
    });
    function send(method, params = {}, sessionId) {
        return new Promise((resolve, reject) => {
            const requestId = ++id;
            pending.set(requestId, {resolve, reject});
            socket.send(JSON.stringify({id: requestId, method, params, sessionId}));
        });
    }

    return send;
}

async function query() {
    const tabs = await getWorkTabs();
    if (tabs.length !== 1) throw Error('실행용 Chrome에서 라이믹스 위하고 화면을 하나만 열어주세요.');

    const send = await connect(tabs[0]);

    if (process.argv[2] === 'snapshot') {
        const {result} = await send('Runtime.evaluate', {
            expression: `(() => {
                const frame = document.getElementById('moon-wehago-frame');
                if (!frame) return null;
                frame.scrollIntoView({block: 'start', inline: 'nearest', behavior: 'instant'});
                const rect = frame.getBoundingClientRect();
                const left = Math.max(0, rect.left);
                const top = Math.max(0, rect.top);
                const width = Math.min(innerWidth, rect.right) - left;
                const height = Math.min(innerHeight, rect.bottom) - top;
                return width > 0 && height > 0
                    ? {x: left + scrollX, y: top + scrollY, width, height, scale: 1} : null;
            })()`,
            returnByValue: true,
        });
        if (!result.value) throw Error('위하고 결과 화면을 캡처할 수 없습니다.');
        const image = await send('Page.captureScreenshot', {
            format: 'jpeg', quality: 72, clip: result.value, captureBeyondViewport: false,
        });
        console.log(JSON.stringify({title: 'data:image/jpeg;base64,' + image.data}));
        return;
    }

    const {root} = await send('DOM.getDocument');
    const {nodeId} = await send('DOM.querySelector', {nodeId: root.nodeId, selector: 'iframe#moon-wehago-frame'});
    if (!nodeId) throw Error('왼쪽 위하고 프레임을 찾을 수 없습니다.');
    const {node} = await send('DOM.describeNode', {nodeId});
    if (!node.frameId) throw Error('왼쪽 위하고 화면이 열릴 때까지 기다려주세요.');

    const {targetInfos} = await send('Target.getTargets');
    const target = targetInfos.find((item) => item.targetId === node.frameId && item.type === 'iframe');
    let sessionId;
    if (target) {
        ({sessionId} = await send('Target.attachToTarget', {targetId: target.targetId, flatten: true}));
    }
    const {executionContextId} = await send('Page.createIsolatedWorld', {
        frameId: node.frameId, worldName: 'moonster-wehago-read',
    }, sessionId);
    const action = process.argv[2] || 'title';
    const operations = {
        title: () => document.title,
        home: () => {
            setTimeout(() => location.assign('https://www.wehago.com/landing/ko/home/'), 150);
            return '위하고 홈페이지 이동 요청';
        },
        service: () => {
            const menu = [...document.querySelectorAll('a[href="#lnd3Service"]')]
                .find((element) => element.textContent.replace(/\s/g, '') === '서비스소개');
            const section = document.getElementById('lnd3Service');
            if (!menu || !section) return null;
            location.hash = menu.hash;
            section.scrollIntoView({block: 'start'});
            return '서비스 소개 메뉴 선택 요청';
        },
    };
    if (!Object.hasOwn(operations, action)) throw Error('등록되지 않은 작업입니다.');
    const expression = 'location.origin === ' + JSON.stringify(wehago)
        + ' ? (' + operations[action].toString() + ')() : null';
    const {result, exceptionDetails} = await send('Runtime.evaluate', {
        expression, contextId: executionContextId, returnByValue: true,
    }, sessionId);
    if (exceptionDetails || typeof result.value !== 'string' || !result.value.trim()) {
        throw Error('위하고 화면에서 해당 작업을 실행할 수 없습니다. 왼쪽 화면을 확인하세요.');
    }
    console.log(JSON.stringify({title: result.value}));
}

const command = process.argv[2];
const task = command === 'launch' || command === 'stop'
    ? (command === 'launch' ? openChrome() : stopChrome())
        .then((message) => console.log(JSON.stringify({title: message})))
    : query();
task.catch((error) => {
    console.error(error.message === 'fetch failed' ? (headless ? '헤드리스 시작을 먼저 눌러주세요.' : '위하고 결과 창을 먼저 열어주세요.') : error.message);
    process.exitCode = 1;
}).finally(() => {
    clearTimeout(deadline);
    socket?.close();
});
