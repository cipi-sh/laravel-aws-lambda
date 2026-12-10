Job #{{ $run->id }} reached you through Amazon SES.

1. Queued by {{ $run->dispatched_on }} (the request that answered your form).
2. Run by {{ $run->processed_on }} (the queue worker Cipi keeps on the server).
3. Sent through Amazon SES, with the app's own identity and IAM user.

A demo of Cipi Serverless — https://cipi.sh/docs/serverless
