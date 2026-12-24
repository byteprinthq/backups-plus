// 9001 to 9020: a way to the S3 machine where everything the client says is late by so many seconds. 9100: takes every call and never answers.
const net = require('net');
for (const seconds of [1, 3, 20]) {
    net.createServer((near) => {
        const far = net.connect(9000, 'bakfar');
        near.on('data', (bytes) => setTimeout(() => far.destroyed || far.write(bytes), seconds * 1000));
        far.on('data', (bytes) => near.write(bytes));
        for (const [one, other] of [[near, far], [far, near]]) {
            one.on('error', () => other.destroy());
            one.on('close', () => setTimeout(() => other.destroy(), seconds * 1000 + 500));
        }
    }).listen(9000 + seconds);
}
net.createServer((near) => near.on('error', () => {})).listen(9100);
