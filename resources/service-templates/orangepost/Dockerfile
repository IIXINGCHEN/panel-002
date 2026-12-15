FROM node:24-bookworm-slim AS build
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates curl && rm -rf /var/lib/apt/lists/*
WORKDIR /app
# Pin upstream so an upstream change cannot silently break the local adapter.
RUN curl -fsSL https://codeload.github.com/0xpratzyy/orangepost/tar.gz/60ce0d9d5a2f8b56d92c9594efed2cffd8364480 | tar -xz --strip-components=1
RUN npm ci
RUN npm run build
COPY runtime ./runtime
RUN cd runtime && npm ci && npx esbuild ../src/worker/index.ts --bundle --platform=node --format=esm --outfile=../worker.mjs && npm prune --omit=dev

FROM node:24-bookworm-slim
ENV NODE_ENV=production
WORKDIR /app
COPY --from=build /app/dashboard/dist ./dashboard/dist
COPY --from=build /app/migrations ./migrations
COPY --from=build /app/worker.mjs ./worker.mjs
COPY --from=build /app/LICENSE ./ORANGEPOST-LICENSE
COPY --from=build /app/runtime ./runtime
RUN mkdir /data && chown node:node /data
USER node
VOLUME /data
EXPOSE 8787
CMD ["node", "runtime/server.mjs"]
