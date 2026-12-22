import { fileURLToPath } from "node:url";
import { db, settings, transact } from "../db.js";
import { SOCIAL_LIBRARY } from "../social-library.js";
import { LIBRARY_FILES, SocialError, checkPost, libraryPath, publicOrigin, socialTargets } from "../social.js";
import { HttpError, serveFile } from "./http.js";

// The auto-poster's admin screens, and the public addresses Instagram and Facebook fetch the
// ready-made photos and videos from (/social/<file>).

const ADS_DIR = fileURLToPath(new URL("../../outputs/ads/", import.meta.url));

export function registerSocialMedia(route) {
  route("GET", "/social/:name", ({ req, res, params }) => {
    const file = LIBRARY_FILES.get(params.name);
    if (!file || !serveFile(req, res, ADS_DIR, file, { cacheControl: "public, max-age=86400" })) throw new HttpError(404, "Not found.");
  });
}

const asHttp = (action) => async (context) => {
  try {
    return await action(context);
  } catch (error) {
    if (error instanceof SocialError) throw new HttpError(400, error.message);
    throw error;
  }
};

function targetsFrom(body) {
  return { instagram: Boolean(body.instagram), facebook: Boolean(body.facebook) };
}

function scheduledFrom(value) {
  if (value === undefined || value === null || value === "") return null;
  const at = Date.parse(value);
  if (!Number.isFinite(at)) throw new SocialError("That date and time isn't valid.");
  return new Date(at).toISOString();
}

function findPost(id) {
  const post = (db().socialPosts ?? []).find((entry) => entry.id === id);
  if (!post) throw new HttpError(404, "Post not found.");
  return post;
}

export function registerSocialAdmin(admin, social) {
  const manager = { role: "manager" };

  admin("GET", "/api/admin/social", () => {
    const posts = social.posts();
    const used = new Set(posts.map((post) => post.libraryId).filter(Boolean));
    const current = settings();
    return {
      targets: socialTargets(),
      origin: publicOrigin(),
      autoPost: current.socialAutoPost,
      everyDays: current.socialEveryDays,
      time: current.socialTime,
      nextAt: current.socialAutoPost ? new Date(social.nextAt()).toISOString() : null,
      posts,
      library: SOCIAL_LIBRARY.map(({ id, kind, title, lang, caption, file }) => ({ id, kind, title, lang, caption, url: libraryPath({ file }), used: used.has(id) }))
    };
  });

  admin("POST", "/api/admin/social/check", async () => ({ accounts: await social.check() }), { role: "owner" });

  admin(
    "POST",
    "/api/admin/social/posts",
    asHttp(({ body }) => {
      const targets = targetsFrom(body);
      const post = body.libraryId ? social.addFromLibrary(String(body.libraryId), { targets }) : social.addUpload({ file: body.image, caption: body.caption, targets, scheduledAt: scheduledFrom(body.scheduledAt), title: body.title });
      if (body.libraryId && (body.caption || body.scheduledAt)) {
        transact((data) => {
          const entry = data.socialPosts.find((item) => item.id === post.id);
          if (body.caption) entry.caption = String(body.caption).trim();
          entry.scheduledAt = scheduledFrom(body.scheduledAt);
          checkPost(entry);
        });
      }
      return { post: findPost(post.id), _log: `Added “${post.title}” to the social posts` };
    }),
    manager
  );

  admin("POST", "/api/admin/social/fill", asHttp(() => {
    const added = social.fill() + social.addSeasonal();
    return { added, _log: added ? `Added ${added} ready-made posts to the social queue` : "" };
  }), manager);

  admin(
    "PUT",
    "/api/admin/social/posts/:id",
    asHttp(({ params, body }) => {
      const post = findPost(params.id);
      if (post.status === "posting") throw new HttpError(409, "That post is going out right now.");
      const next = { ...post, caption: String(body.caption ?? post.caption).trim(), targets: targetsFrom(body), scheduledAt: scheduledFrom(body.scheduledAt) };
      checkPost(next);
      transact((data) => {
        const entry = data.socialPosts.find((item) => item.id === params.id);
        Object.assign(entry, { caption: next.caption, targets: next.targets, scheduledAt: next.scheduledAt });
      });
      return { post: findPost(params.id), _log: `Edited the social post “${post.title}”` };
    }),
    manager
  );

  admin(
    "POST",
    "/api/admin/social/posts/:id/move",
    ({ params, body }) => {
      findPost(params.id);
      transact((data) => {
        const list = data.socialPosts;
        const index = list.findIndex((item) => item.id === params.id);
        // Moves past posts that already went out, so it changes the order of the waiting ones.
        const step = body.direction === "up" ? -1 : 1;
        let target = index + step;
        while (target >= 0 && target < list.length && list[target].status !== "queued") target += step;
        if (target < 0 || target >= list.length) return;
        [list[index], list[target]] = [list[target], list[index]];
      });
      return { ok: true, _log: "" };
    },
    manager
  );

  // Posting can take minutes (Instagram processes Reels first), so it runs in the background and the
  // admin panel watches the post's status.
  admin(
    "POST",
    "/api/admin/social/posts/:id/publish",
    ({ params }) => {
      const post = findPost(params.id);
      if (post.status === "posting") throw new HttpError(409, "That post is already going out.");
      if (post.status === "posted") throw new HttpError(409, "That post has already gone out everywhere it was meant to.");
      social.publish(params.id).catch((error) => console.error("Posting failed:", error.message));
      return { ok: true, _log: `Posted “${post.title}” to Instagram/Facebook` };
    },
    manager
  );

  admin(
    "DELETE",
    "/api/admin/social/posts/:id",
    ({ params }) => {
      const post = findPost(params.id);
      if (post.status === "posting") throw new HttpError(409, "That post is going out right now.");
      transact((data) => (data.socialPosts = data.socialPosts.filter((item) => item.id !== params.id)));
      return { ok: true, _log: `Removed the social post “${post.title}”` };
    },
    manager
  );
}
