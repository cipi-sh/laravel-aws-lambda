<!DOCTYPE html>
<html lang="en">
    <body style="font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; color: #1c1917; line-height: 1.5;">
        <h1 style="font-size: 20px;">Job #{{ $run->id }} reached you through Amazon SES</h1>
        <p>This is the path it took:</p>
        <ol>
            <li>Queued by <strong>{{ $run->dispatched_on }}</strong> (the request that answered your form).</li>
            <li>Run by <strong>{{ $run->processed_on }}</strong> (the queue worker Cipi keeps on the server).</li>
            <li>Sent through Amazon SES, with the app's own identity and IAM user.</li>
        </ol>
        <p style="color: #78716c; font-size: 13px;">
            A demo of Cipi Serverless — <a href="https://cipi.sh/docs/serverless">cipi.sh/docs/serverless</a>
        </p>
    </body>
</html>
