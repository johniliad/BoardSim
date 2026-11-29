/**
 * Operational privacy and retention notice.
 *
 * This page intentionally limits itself to facts the implementation can prove:
 * retention ceilings, deletion, sharing and the data model. It is linked before a
 * run starts because a policy hidden in a footer after the fact is not notice.
 */
export default function Privacy() {
  return (
    <section className="bs-section">
      <div className="bs-container bs-prose bs-reading">
        <p className="bs-eyebrow">Privacy and retention</p>
        <h1>What happens to a run</h1>
        <p className="bs-lead">
          BoardSim has no accounts, no analytics script and no advertising identifier. A run is a
          structured simulation record with an unguessable identifier, kept briefly and then deleted.
        </p>

        <h2>What is stored</h2>
        <ul>
          <li>The scenario identifier, difficulty, risk-appetite and board-persona settings.</li>
          <li>Your three option choices and the structured board fields you selected.</li>
          <li>The computed dimension scores, total, evidence chain and release pins.</li>
          <li>
            If you create a share link, the server stores the token only as a hash, together with
            the selected run identifiers and its creation, expiry and revocation timestamps. This
            browser keeps the active token locally so you can revoke or replace the link.
          </li>
        </ul>
        <p>
          The board room does not accept free text. The five-minute demo is not stored. The rate
          limiter keeps only a short-lived digest derived from the client address, not the plain
          address.
        </p>

        <h2>How long it is kept</h2>
        <p>
          A completed run reaches its retention deadline seven days after finalisation. An abandoned
          run uses its creation time. The scheduled purge physically deletes overdue runs, so removal
          happens at the next successful purge after the deadline rather than exactly at it. A share
          link lasts at most seven days and never beyond the oldest run it contains. Sharing does not
          extend retention.
        </p>
        <p>
          Backups are not excluded. Backup copies can persist according to the host's backup
          rotation. The fourteen-day figure in the deployment documentation is an operational target,
          not an application-enforced guarantee: it assumes timely purge and approximately seven-day
          backup rotation, both outside the application's control. Backup copies are not served
          through the application, and the application has no mechanism for selectively restoring a
          deleted run. A full disaster-recovery restore can nevertheless reintroduce records as they
          existed when the backup was taken.
        </p>

        <h2>What you control</h2>
        <ul>
          <li>
            The result page lets you download the complete explanation as JSON before deleting it.
          </li>
          <li>
            The delete button physically removes the run, its decisions, board selections and event
            evidence. After deletion the result can no longer be opened or verified because it no
            longer exists.
          </li>
          <li>
            Profile membership and result history are held in your browser until you remove them.
            An expired server run cannot be opened, but its dead identifier can remain in that local
            history. “Forget everything” revokes the active share link first and then clears the
            browser-held profile data.
          </li>
          <li>A share link can be revoked independently; revocation does not delete the runs.</li>
        </ul>

        <h2>The bearer-link consequence</h2>
        <p>
          There is no login. Whoever possesses a run address can open that result and can delete it.
          Treat a result address like a document link. Share links are separate, read-only,
          time-limited and revocable.
        </p>

        <h2>Status of this notice</h2>
        <p>
          This is the product's operational retention notice. It is not a substitute for controller
          details or legal review where those are required; it does not invent either. The public
          author and operator contact route is{' '}
          <a href="https://www.iliadis.net/#john-iliadis" rel="author">
            iliadis.net
          </a>
          .
        </p>
      </div>
    </section>
  );
}
