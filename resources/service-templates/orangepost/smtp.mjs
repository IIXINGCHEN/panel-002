import nodemailer from 'nodemailer';

const address = (value) =>
    value && typeof value === 'object'
        ? { name: value.name, address: value.email }
        : value;
const addresses = (value) =>
    Array.isArray(value) ? value.map(address) : address(value);

export function smtpBinding(config) {
    if (!config.SMTP_HOST)
        throw new Error('SMTP_HOST is required for local email sending');
    const transport = nodemailer.createTransport({
        host: config.SMTP_HOST,
        port: Number(config.SMTP_PORT || 587),
        secure: config.SMTP_SECURE === 'true',
        requireTLS: config.SMTP_REQUIRE_TLS !== 'false',
        ...(config.SMTP_USER
            ? { auth: { user: config.SMTP_USER, pass: config.SMTP_PASSWORD } }
            : {}),
        connectionTimeout: 15000,
        greetingTimeout: 15000,
        socketTimeout: 30000,
        disableFileAccess: true,
        disableUrlAccess: true,
    });
    return {
        async send(message) {
            const result = await transport.sendMail({
                ...message,
                from: address(message.from),
                to: addresses(message.to),
                cc: addresses(message.cc),
                bcc: addresses(message.bcc),
                replyTo: address(message.replyTo),
                attachments: message.attachments?.map((attachment) => ({
                    filename: attachment.filename,
                    contentType: attachment.type,
                    contentDisposition: attachment.disposition,
                    cid: attachment.contentId,
                    content:
                        typeof attachment.content === 'string'
                            ? Buffer.from(attachment.content, 'base64')
                            : Buffer.from(attachment.content),
                })),
            });
            // Retrying an accepted transaction would duplicate mail for accepted recipients.
            if (result.rejected?.length)
                console.error(
                    `SMTP rejected ${result.rejected.length} recipients in an otherwise accepted message`,
                );
            return { messageId: result.messageId };
        },
        close: () => transport.close(),
    };
}
