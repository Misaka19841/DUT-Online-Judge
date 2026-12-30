# PyPy 3 上线

在 DOJ 容器内用 root 执行以下命令。

```bash
cd /opt/uoj && git pull --ff-only && bash judger/install-pypy3.sh
```

脚本会安装 PyPy 3、编译并更新判题器。完成后普通题即可选择 PyPy 3，无需重启容器。
