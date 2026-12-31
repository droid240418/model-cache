"""Run both real Swoole process modes with isolated services inherited from the environment."""
import json
import os
import signal
import subprocess
import time
from urllib.request import urlopen
from pathlib import Path

root = Path(__file__).resolve().parent.parent
(root / 'runtime').mkdir(exist_ok=True)
for index, mode in enumerate(("base", "process")):
    port = 19501 + index
    with open(root / "runtime" / ("server-" + mode + ".log"), "w+") as log:
        child = subprocess.Popen([os.environ.get("PHP_BINARY", "php"), str(root / "bin/server-smoke.php"), mode, str(port)], cwd=root, stdout=log, stderr=log, start_new_session=True)
        try:
            deadline = time.monotonic() + 20
            while True:
                try:
                    with urlopen("http://127.0.0.1:%d/" % port, timeout=3) as response:
                        data = json.load(response)
                    break
                except Exception:
                    # 监听端口尚未就绪可以重试，进程退出或超过启动期限后继续等待已无意义。
                    if (
                        # 子进程退出后端口不会再由本次启动提供。
                        child.poll() is not None
                        # 仍存活也要限制重试时长，防止启动挂起。
                        or time.monotonic() > deadline
                    ):
                        log.seek(0)
                        raise RuntimeError(mode + " startup failed: " + log.read())
                    time.sleep(0.1)
            for attempt in range(6):
                with urlopen("http://127.0.0.1:%d/" % port, timeout=5) as response:
                    data = json.load(response)
                # 同时核对实际 SQL、合并加载次数和退出清理，防止跨请求残留造成假命中。
                assert (
                    # 六个并发调用只允许一次真实查询。
                    data["queries"] == 1
                    # 合并应发生在请求层，不能依赖底层偶然命中。
                    and data["loads"] == 1
                    # 处理器返回后不能将当前状态留给下一个请求。
                    and data["released"]
                ), (mode, data)
            print(mode + ": 2 workers, 6 repeated requests; each request issued one DB query for 6 parallel ID lookups; scope released", flush=True)
        finally:
            os.killpg(child.pid, signal.SIGTERM)
            try:
                child.wait(timeout=5)
            except subprocess.TimeoutExpired:
                # 正常退出超时后只终止本轮独立进程组，避免残留 Worker 占用测试端口。
                os.killpg(child.pid, signal.SIGKILL)
                child.wait()
