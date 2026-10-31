import Link from 'next/link';
import { StateMessage } from '@/components/ui/StateMessage';

export default function NotFound() {
  return (
    <div className="container-xxl py-5">
      <StateMessage
        title="We couldn't find that"
        description="The train, station or page doesn't exist in our dataset. Check the number or code and try again."
        action={
          <div className="d-flex gap-2 justify-content-center">
            <Link href="/trains" className="btn btn-rv">
              Search trains
            </Link>
            <Link href="/" className="btn btn-rv-ghost">
              Back to radar
            </Link>
          </div>
        }
      />
    </div>
  );
}
