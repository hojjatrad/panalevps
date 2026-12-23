#!/usr/bin/env bash
# سرویس‌های بدون پنل روی یک سرور تمیز، و اتصال واقعی کلاینت با کانفیگی که ربات می‌سازد
set -Eeuo pipefail
trap 'echo "✘ خط $LINENO: $BASH_COMMAND"' ERR
docker pull -q jrei/systemd-ubuntu:24.04 > /dev/null
cd "$(dirname "$0")/../.."
docker run -d --name vps --privileged --cgroupns=host -v /sys/fs/cgroup:/sys/fs/cgroup:rw -v "$PWD:/src:ro" jrei/systemd-ubuntu:24.04 > /dev/null
sleep 5
docker exec -i vps bash -Eeuo pipefail <<'IN'
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq openssh-server sudo openssl curl xz-utils iproute2 iptables openvpn easy-rsa ocserv openconnect xl2tpd ppp procps > /dev/null 2>&1
echo 'root:Ssh-Pass-1' | chpasswd
sed -i 's/^#\?PermitRootLogin.*/PermitRootLogin yes/' /etc/ssh/sshd_config
mkdir -p /run/sshd; systemctl restart ssh

# OpenVPN با همان چیدمان نصب‌کننده‌های رایج
make-cadir /etc/openvpn/easy-rsa; cd /etc/openvpn/easy-rsa
export EASYRSA_BATCH=1 EASYRSA_CRL_DAYS=3650
./easyrsa init-pki > /dev/null 2>&1; ./easyrsa build-ca nopass > /dev/null 2>&1; ./easyrsa build-server-full server nopass > /dev/null 2>&1; ./easyrsa gen-crl > /dev/null 2>&1
cp pki/ca.crt pki/crl.pem pki/issued/server.crt pki/private/server.key /etc/openvpn/; chmod 644 /etc/openvpn/crl.pem
openvpn --genkey secret /etc/openvpn/tls-crypt.key; mkdir -p /etc/openvpn/ccd
cat > /etc/openvpn/server.conf <<'C'
port 1194
proto tcp
dev tun
user nobody
group nogroup
persist-key
persist-tun
topology subnet
server 10.8.0.0 255.255.255.0
ca ca.crt
cert server.crt
key server.key
dh none
crl-verify crl.pem
tls-crypt tls-crypt.key
client-config-dir /etc/openvpn/ccd
auth SHA256
cipher AES-128-GCM
C
cat > /etc/openvpn/client-template.txt <<'C'
client
proto tcp-client
remote 127.0.0.1 1194
dev tun
resolv-retry 5
nobind
persist-key
persist-tun
remote-cert-tls server
auth SHA256
cipher AES-128-GCM
route-nopull
connect-retry-max 2
C
systemctl start openvpn@server

# ocserv
openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj /CN=vpn.test -keyout /etc/ocserv/key.pem -out /etc/ocserv/cert.pem 2> /dev/null
touch /etc/ocserv/ocpasswd
cat > /etc/ocserv/ocserv.conf <<'C'
auth = "plain[passwd=/etc/ocserv/ocpasswd]"
tcp-port = 4443
udp-port = 4443
run-as-user = nobody
run-as-group = daemon
socket-file = /run/ocserv-socket
server-cert = /etc/ocserv/cert.pem
server-key = /etc/ocserv/key.pem
max-clients = 16
max-same-clients = 2
keepalive = 300
try-mtu-discovery = false
auth-timeout = 40
max-ban-score = 0
cookie-timeout = 300
use-occtl = true
pid-file = /run/ocserv.pid
device = vpns
ipv4-network = 10.9.0.0
ipv4-netmask = 255.255.255.0
C
systemctl restart ocserv

# shadowsocks-rust
version="$(curl -fsSL https://api.github.com/repos/shadowsocks/shadowsocks-rust/releases/latest | grep -o '"tag_name": *"[^"]*"' | cut -d'"' -f4)"
curl -fsSL "https://github.com/shadowsocks/shadowsocks-rust/releases/download/$version/shadowsocks-$version.x86_64-unknown-linux-gnu.tar.xz" | tar xJ -C /usr/local/bin
mkdir -p /etc/shadowsocks-rust
printf '{"server":"0.0.0.0","server_port":8388,"method":"2022-blake3-aes-128-gcm","password":"%s","mode":"tcp_only"}\n' "$(openssl rand -base64 16)" > /etc/shadowsocks-rust/config.json
cat > /etc/systemd/system/shadowsocks-rust.service <<'C'
[Service]
ExecStart=/usr/local/bin/ssserver -c /etc/shadowsocks-rust/config.json
[Install]
WantedBy=multi-user.target
C
systemctl daemon-reload; systemctl start shadowsocks-rust
sleep 2; systemctl is-active ssh openvpn@server ocserv shadowsocks-rust xl2tpd || systemctl --failed
touch /etc/ppp/chap-secrets
IN
ip="$(docker inspect vps -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}')"
run() { echo "=== $1" >> /tmp/ssh.txt; php tests/ci/panels.php "{\"ssh_host\":\"$ip\",\"ssh_port\":22,\"ssh_user\":\"root\",\"ssh_password\":\"Ssh-Pass-1\",\"options\":$2}" "$1" | tee -a /tmp/ssh.txt; }
inside='docker cp {file} vps:/tmp/client.conf > /dev/null && docker exec vps bash -c'
code=0

echo '=== OpenVPN'
CONNECT="$inside 'rm -f /tmp/o.log; timeout 14 openvpn --config /tmp/client.conf --dev tun9 --log /tmp/o.log; tail -2 /tmp/o.log; grep -q \"Initialization Sequence Completed\" /tmp/o.log'" run openvpn '{}' || code=1
echo '=== ocserv'
CONNECT="$inside 'u=\$(sed -n \"s/^نام کاربری: //p\" /tmp/client.conf); p=\$(sed -n \"s/^رمز: //p\" /tmp/client.conf); pin=pin-sha256:\$(openssl x509 -in /etc/ocserv/cert.pem -pubkey -noout | openssl pkey -pubin -outform der | openssl dgst -sha256 -binary | base64); echo \"\$p\" | timeout 15 openconnect --authenticate --servercert \$pin --user \"\$u\" --passwd-on-stdin https://127.0.0.1:4443 2>&1 | grep -q ^COOKIE='" run ocserv '{"host":"127.0.0.1:4443"}' || code=1
echo '=== Shadowsocks'
docker exec vps bash -c 'mkdir -p /tmp/www && echo ok > /tmp/www/index.html; command -v python3 > /dev/null || apt-get install -y -qq python3 > /dev/null 2>&1'; docker exec -d vps bash -c 'cd /tmp/www && python3 -m http.server 8099'
CONNECT="$inside 'pkill sslocal; sleep 1; (timeout 12 sslocal -b 127.0.0.1:1099 --server-url \"\$(head -1 /tmp/client.conf)\" > /tmp/ss.log 2>&1 &) ; sleep 2; curl -fsS --max-time 7 -o /dev/null -x socks5h://127.0.0.1:1099 http://127.0.0.1:8099/'" run shadowsocks '{"host":"127.0.0.1"}' || code=1
echo '=== L2TP'
run l2tp '{"host":"127.0.0.1","psk":"shared"}' || code=1
docker exec vps cat /etc/ppp/chap-secrets | head -3
echo '=== خلاصه'; grep '^===\|^✘\|موفق$' /tmp/ssh.txt
exit $code
